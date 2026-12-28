<?php

/**
 * Course overview equivalents, prefixed routes and SEO parity.
 *
 * One process, explicit resets: the product caches the launch set and each
 * course's equivalents for the request, exactly as WordPress expects.
 */

declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

/** Pinned SHA-256 of the vendored shared helper. */
// Site Platform contracts/equivalents/v1, revision 3 (English tagged en-GB and en_GB).
const IARF_PUBLIC_EQUIVALENTS_V1_SHA256 = '8d8c3311975bbf2f5d14d8e64da289cf7fab4a5852a03dc067611d95f5d6fcb6';

$GLOBALS['iarf_test_options']     = array();
$GLOBALS['iarf_test_filters']     = array();
$GLOBALS['iarf_test_redirects']   = array();
$GLOBALS['iarf_test_status']      = array();
$GLOBALS['iarf_test_courses']     = array();
$GLOBALS['iarf_test_snapshots']   = array();
$GLOBALS['iarf_test_enrich']      = array();
$GLOBALS['iarf_test_registry']    = array( 'en', 'pl', 'de' );
$GLOBALS['iarf_test_logged_in']   = false;
$GLOBALS['iarf_test_method']      = 'GET';
$GLOBALS['iarf_test_overview_ok'] = true;
$GLOBALS['iarf_test_pages']       = array();
$GLOBALS['iarf_test_is_404']      = false;
$GLOBALS['iarf_test_rewrite_rules'] = array();
$GLOBALS['iarf_test_rewrite_flushes'] = 0;
$GLOBALS['iarf_test_course_reads'] = 0;
$GLOBALS['iarf_test_snapshot_reads'] = 0;
$GLOBALS['iarf_test_enrich_calls'] = 0;
$GLOBALS['iarf_test_object_cache'] = array();
$GLOBALS['iarf_test_user_meta']    = array();

const DAY_IN_SECONDS = 86400;

final class Iarf_Test_Redirect extends RuntimeException {
	public function __construct( public string $location, public int $status ) {
		parent::__construct( 'redirect' );
	}
}

/* ---------------------------------------------------------------- WordPress */

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['iarf_test_filters'][ $tag ][ (int) $priority ][] = $callback;
	return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function did_action( $tag ) {
	return (int) ( $GLOBALS['iarf_test_did_actions'][ $tag ] ?? 0 );
}

function doing_action( $tag = null ) {
	return null !== $tag && ( $GLOBALS['iarf_test_doing_action'] ?? '' ) === $tag;
}

// The site configures its address prefixes through the filter; these tests read a site with the six prefixes.
add_filter( 'iarf_network_prefix_languages', static fn( $value ) => array( 'de', 'hi', 'hu', 'ja', 'nl', 'pl' ) );

function apply_filters( $tag, $value, ...$args ) {
	$callbacks = $GLOBALS['iarf_test_filters'][ $tag ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $by_priority ) {
		foreach ( $by_priority as $callback ) {
			$value = $callback( $value, ...$args );
		}
	}
	return $value;
}

function remove_all_filters( $tag ) {
	unset( $GLOBALS['iarf_test_filters'][ $tag ] );
}

function get_locale() {
	return 'en_US';
}
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['iarf_test_options'] ) ? $GLOBALS['iarf_test_options'][ $key ] : $default;
}

function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['iarf_test_options'][ $key ] = $value;
	return true;
}

function home_url( $path = '' ) {
	return rtrim( 'https://iarf.test', '/' ) . '/' . ltrim( (string) $path, '/' );
}

function wp_parse_url( $url, $component = -1 ) {
	return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component );
}

function trailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_title( $value ) {
	$title = strip_tags( (string) $value );
	// Preserve escaped octets, drop stray percent signs, then encode any
	// remaining non-ASCII characters exactly as WordPress does.
	$title = preg_replace( '|%([a-fA-F0-9][a-fA-F0-9])|', '---$1---', $title );
	$title = str_replace( '%', '', $title );
	$title = preg_replace( '|---([a-fA-F0-9][a-fA-F0-9])---|', '%$1', $title );
	if ( 1 === preg_match( '/[\x80-\xff]/', $title ) ) {
		$encoded = '';
		foreach ( preg_split( '//u', $title, -1, PREG_SPLIT_NO_EMPTY ) as $character ) {
			$encoded .= strlen( $character ) === 1
				? $character
				: '%' . implode( '%', str_split( bin2hex( $character ), 2 ) );
		}
		$title = $encoded;
	}
	$title = strtolower( $title );
	$title = preg_replace( '/[^%a-z0-9_-]+/', '-', $title );
	$title = preg_replace( '/-+/', '-', $title );
	return trim( $title, '-' );
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function absint( $value ) {
	return abs( (int) $value );
}

function esc_html__( $text, $domain = '' ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function wp_date( $format, $timestamp = null, $timezone = null ) {
	return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format );
}
function esc_attr( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_url_raw( $value ) {
	return (string) $value;
}

function esc_url( $value ) {
	return (string) $value;
}

function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function get_bloginfo( $field = 'name' ) {
	return 'description' === $field ? 'A worldwide fellowship' : 'IARF';
}

function get_site_icon_url( $size = 512 ) {
	return '';
}

function attachment_url_to_postid( $url ) {
	return 0;
}

// The site's clock is one hour ahead of UTC, and mysql2date() reads a date as the site's time.
function get_date_from_gmt( $date, $format = 'Y-m-d H:i:s' ) {
	return ( new DateTimeImmutable( (string) $date, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( '+01:00' ) )->format( $format );
}

function mysql2date( $format, $date, $translate = true ) {
	return ( new DateTimeImmutable( (string) $date, new DateTimeZone( '+01:00' ) ) )->format( $format );
}

function __( $text, $domain = '' ) {
	return $text;
}

function add_query_arg( $args, $url = '' ) {
	if ( ! is_array( $args ) ) {
		return $url;
	}
	$parts = parse_url( (string) $url );
	$query = array();
	if ( isset( $parts['query'] ) ) {
		parse_str( $parts['query'], $query );
		$query = urlencode_deep( $query );
	}
	foreach ( $args as $key => $value ) {
		$query[ $key ] = $value;
	}
	$base = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' );
	$qs   = _http_build_query( $query );
	return '' === $qs ? $base : $base . '?' . $qs;
}

/** WordPress build_query(): values are written verbatim, never re-encoded. */
function _http_build_query( $data, $prefix = null, $sep = '&' ) {
	$ret = array();
	foreach ( (array) $data as $key => $value ) {
		if ( is_int( $key ) && null !== $prefix ) {
			$key = $prefix . $key;
		} elseif ( null !== $prefix ) {
			$key = $prefix . '[' . $key . ']';
		}
		if ( is_array( $value ) ) {
			$ret[] = _http_build_query( $value, $key, $sep );
		} elseif ( is_scalar( $value ) ) {
			$ret[] = $key . '=' . $value;
		}
	}
	return implode( $sep, $ret );
}

function urlencode_deep( $value ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = urlencode_deep( $item );
		}
		return $value;
	}
	return is_scalar( $value ) ? urlencode( (string) $value ) : $value;
}

function rawurlencode_deep( $value ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = rawurlencode_deep( $item );
		}
		return $value;
	}
	return is_scalar( $value ) ? rawurlencode( (string) $value ) : $value;
}

function determine_locale() {
	return $GLOBALS['iarf_test_determined_locale'] ?? 'en_US';
}

function get_user_locale( $user = 0 ) {
	return $GLOBALS['iarf_test_user_locale'] ?? 'en_US';
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	return $GLOBALS['iarf_test_user_meta'][ (int) $user_id ][ $key ] ?? '';
}

function get_current_user_id() {
	return (int) ( $GLOBALS['iarf_test_current_user_id'] ?? 0 );
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	$found = isset( $GLOBALS['iarf_test_object_cache'][ $group ] ) && array_key_exists( $key, $GLOBALS['iarf_test_object_cache'][ $group ] );
	return $found ? $GLOBALS['iarf_test_object_cache'][ $group ][ $key ] : false;
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	$GLOBALS['iarf_test_object_cache'][ $group ][ $key ] = $data;
	return true;
}

function get_query_var( $var, $default = '' ) {
	return $GLOBALS['wp_query'] instanceof WP_Query ? $GLOBALS['wp_query']->get( $var, $default ) : $default;
}

function status_header( $code ) {
	$GLOBALS['iarf_test_status'][] = (int) $code;
}

function nocache_headers() {
	$GLOBALS['iarf_test_nocache'] = ( $GLOBALS['iarf_test_nocache'] ?? 0 ) + 1;
}

function is_user_logged_in() {
	return (bool) $GLOBALS['iarf_test_logged_in'];
}

function is_admin() {
	return false;
}

function is_404() {
	return (bool) $GLOBALS['iarf_test_is_404'];
}

function wp_doing_ajax() {
	return false;
}

function wp_safe_redirect( $location, $status = 302, $context = '' ) {
	$GLOBALS['iarf_test_redirects'][] = array( 'location' => $location, 'status' => $status );
	throw new Iarf_Test_Redirect( (string) $location, (int) $status );
}

function add_rewrite_rule( $pattern, $target, $position = 'bottom' ) {
	$GLOBALS['iarf_test_rewrite_rules'][] = array( $pattern, $target, $position );
}

function flush_rewrite_rules( $hard = true ) {
	++$GLOBALS['iarf_test_rewrite_flushes'];
}

function get_post( $post_id ) {
	return $GLOBALS['iarf_test_pages'][ (int) $post_id ] ?? null;
}

function get_page_uri( $post_id ) {
	return $GLOBALS['iarf_test_pages'][ (int) $post_id ]->uri ?? '';
}

function strip_shortcodes( $content ) {
	return $content;
}

function wp_strip_all_tags( $text, $remove_breaks = false ) {
	return strip_tags( (string) $text );
}

function wp_html_excerpt( $text, $length, $more = '' ) {
	$text = (string) $text;
	return strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text;
}

class WP_Query {
	public array $query_vars = array();
	public bool $is_404 = false;

	public function get( $var, $default = '' ) {
		return $this->query_vars[ $var ] ?? $default;
	}

	public function set( $var, $value ) {
		$this->query_vars[ $var ] = $value;
	}

	public function set_404() {
		$this->is_404 = true;
	}
}

abstract class WP_Sitemaps_Provider {
	public $name = '';
	public $object_type = '';
	abstract public function get_url_list( $page_num, $object_subtype = '' );
	abstract public function get_max_num_pages( $object_subtype = '' );
}

/* ---------------------------------------------------------------- LMS doubles */

final class IARF_LMS_Permalink_Service {
	public static function course_path( $course, $tab = '', $session = null ) {
		if ( ! is_object( $course ) || empty( $course->slug ) ) {
			return '';
		}
		// Mirrors the service: stored slugs are percent-encoded, encode once.
		return '/network/courses/' . rawurlencode( rawurldecode( (string) $course->slug ) ) . '/';
	}

	public static function course_url( $course, $tab = '', $session = null ) {
		$path = self::course_path( $course, $tab, $session );
		return '' === $path ? '' : home_url( $path );
	}

	public static function resolve_course( $identifier ) {
		$identifier = rawurldecode( trim( (string) $identifier ) );
		foreach ( $GLOBALS['iarf_test_courses'] as $course ) {
			if ( ctype_digit( $identifier ) && (int) $identifier === (int) $course->id ) {
				return $course;
			}
			if ( ! ctype_digit( $identifier ) && sanitize_title( $identifier ) === $course->slug ) {
				return $course;
			}
		}
		return null;
	}
}

final class IARF_Course_Service {
	public function get_course( $identifier, $user_id = 0, $view = '' ) {
		if ( is_object( $identifier ) ) {
			$identifier = $identifier->id ?? 0;
		}
		++$GLOBALS['iarf_test_course_reads'];
		return $GLOBALS['iarf_test_snapshots'][ (int) $identifier ] ?? null;
	}

	public function get_courses( $scope = 'all', $user_id = 0, $options = array(), &$records = null ) {
		return array_values( $GLOBALS['iarf_test_snapshots'] );
	}
}

/** The published revision payload, as the reader decodes it. */
final class IARF_LMS_Published_Snapshot_Reader {
	public function get( $course_id, $require_active_course = true ) {
		++$GLOBALS['iarf_test_snapshot_reads'];
		$snapshot = $GLOBALS['iarf_test_snapshots'][ (int) $course_id ] ?? null;
		return null === $snapshot ? null : array(
			'course'        => array(
				'title'           => $snapshot->title,
				'source_language' => $snapshot->source_language,
			),
			'languages'     => array(),
			'localizations' => array(),
			'syllabus'      => array(),
			'media_tracks'  => array(),
		);
	}
}

final class IARF_LMS_Access_Policy {
	public static function can_view_overview( $course, $user_id = 0 ) {
		return ! empty( $GLOBALS['iarf_test_overview_ok'] );
	}
}

final class IARF_LMS_Localization_Service {
	public static function normalize_language( $value ) {
		$value = trim( str_replace( '_', '-', (string) $value ) );
		$legacy = array(
			'en' => 'en', 'english' => 'en', 'du' => 'nl', 'dutch' => 'nl',
			'ge' => 'de', 'german' => 'de', 'hu' => 'hu', 'hungarian' => 'hu',
		);
		$key = strtolower( $value );
		if ( isset( $legacy[ $key ] ) ) {
			$value = $legacy[ $key ];
		}
		if ( '' === $value ) {
			return 'und';
		}
		$parts = explode( '-', $value );
		if ( 1 !== preg_match( '/^[A-Za-z]{2,8}$/', $parts[0] ) ) {
			return '';
		}
		$parts[0] = strtolower( $parts[0] );
		return implode( '-', $parts );
	}

	public function get_languages( $enabled_only = true ) {
		return array_map(
			static function ( $code ) {
				return array( 'language_code' => $code, 'language' => $code );
			},
			$GLOBALS['iarf_test_registry']
		);
	}

	public function enrich_course_response( $course, $requested = '', $include_working = false, $site_default = false ) {
		++$GLOBALS['iarf_test_enrich_calls'];
		$language = self::normalize_language( $requested );
		$source   = self::normalize_language( $course->source_language ?? 'en' );
		$course->source_language    = $source;
		$course->requested_language = $language;
		$fixture = $GLOBALS['iarf_test_enrich'][ (int) $course->id ] ?? array();
		// available_languages is a course-level projection: the same rows come
		// back whatever language was requested, exactly like the service.
		$rows = $fixture['rows'] ?? array(
			array( 'language' => $source, 'source' => true, 'has_translated_session' => true ),
		);
		$map = $fixture[ strtolower( $language ) ] ?? null;
		if ( null === $map ) {
			$course->resolved_language = $source;
			$course->fallback_used     = '' !== $language && $language !== $source;
		} else {
			$course->resolved_language = $map['resolved'] ?? $language;
			$course->fallback_used     = ! empty( $map['fallback'] );
			if ( isset( $map['title'] ) ) {
				$course->title = $map['title'];
			}
			if ( isset( $map['description'] ) ) {
				$course->description = $map['description'];
			}
		}
		$course->available_languages = $rows;
		return $course;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-cover-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/seo-handler.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/rewrites.php';

/* ---------------------------------------------------------------- helpers */

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Course equivalents test failed: {$message}\n" );
		exit( 1 );
	}
}

function reset_request(): void {
	unset(
		$GLOBALS['iarf_network_public_content_languages_cache'],
		$GLOBALS['iarf_network_declared_content_languages_cache'],
		$GLOBALS['iarf_network_equivalents_cache'],
		$GLOBALS['iarf_network_prefixed_course_handled'],
		$GLOBALS['iarf_network_prefixed_lms_decision'],
		$GLOBALS['iarf_network_accepted_content_language'],
		$GLOBALS['iarf_network_content_language'],
		$GLOBALS['iarf_network_course_slug']
	);
	iarf_network_set_content_language( null );
	$GLOBALS['wp_query']           = new WP_Query();
	$GLOBALS['iarf_test_redirects'] = array();
	$GLOBALS['iarf_test_status']    = array();
	$GLOBALS['iarf_test_logged_in'] = false;
	$GLOBALS['iarf_test_method']    = 'GET';
	$GLOBALS['iarf_test_is_404']    = false;
	$GLOBALS['iarf_test_course_reads'] = 0;
	$GLOBALS['iarf_test_snapshot_reads'] = 0;
	$GLOBALS['iarf_test_enrich_calls'] = 0;
	// Each case starts cold, as on a site without a persistent object cache.
	$GLOBALS['iarf_test_object_cache'] = array();
	unset( $GLOBALS['iarf_lms_catalogue_equivalent_languages'] );
	$_GET  = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	unset( $_SERVER['REQUEST_URI'], $GLOBALS['wp'] );
	remove_all_filters( 'iarf_public_content_languages' );
}

function seed_course( int $id, string $slug, string $source = 'en' ): object {
	$course               = new stdClass();
	$course->id           = $id;
	$course->slug         = $slug;
	$course->title        = 'Course ' . $id;
	$course->description  = 'Description ' . $id;
	$course->source_language = $source;
	$course->created_at   = '2026-01-01 10:00:00';
	$course->updated_at   = '2026-02-01 10:00:00';
	$course->image_url    = '';
	$course->status       = 'published';
	$course->published_revision_id = 1;
	$GLOBALS['iarf_test_courses'][ $id ]   = $course;
	$GLOBALS['iarf_test_snapshots'][ $id ] = clone $course;
	return $course;
}

function translated_row( string $language, bool $has_session = true ): array {
	return array(
		'language'               => $language,
		'has_translated_session' => $has_session,
		'source'                 => false,
	);
}

function enable_public_reads( array $canaries = array() ): void {
	$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = $canaries;
}

function base_document(): array {
	return array(
		'title'          => 'Base',
		'document_title' => 'Base',
		'description'    => 'Base',
		'canonical'      => '',
		'type'           => 'website',
		'image'          => array(),
		'published'      => '',
		'modified'       => '',
		'robots'         => array( 'noindex' => false, 'nofollow' => false ),
		'schema'         => array(),
	);
}

function schema_node( array $document, string $type ): ?array {
	foreach ( (array) ( $document['schema'] ?? array() ) as $node ) {
		if ( isset( $node['@type'] ) && $type === $node['@type'] ) {
			return $node;
		}
	}
	return null;
}

/* ---------------------------------------------------------------- fixtures */

$main = seed_course( 41, 'test-course' );
enable_public_reads();
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';
// The fixture's launch set is pl and de. Tests that call hu "unlaunched" mean this fixture, not production, where all six languages are launched.
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );
$GLOBALS['iarf_test_enrich'][41] = array(
	'rows' => array(
		array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
		translated_row( 'pl' ),
		translated_row( 'de' ),
	),
	'pl' => array(
		'resolved'    => 'pl',
		'fallback'    => false,
		'title'       => 'Kurs testowy',
		'description' => 'Opis kursu',
	),
	'de' => array(
		'resolved'    => 'de',
		'fallback'    => false,
		'title'       => 'Testkurs',
		'description' => 'Kursbeschreibung',
	),
);

/* ---------------------------------------------------------------- 1. helper */

check( IARF_Public_Equivalents_V1::REVISION >= 1, 'the vendored helper must be the v1 revision' );
// The shared shape, exactly as Site Platform's copy answers it on a shared install (it loads first):
// contract v1 revision 3, English tagged as the site's English (the hash pin below holds the copy to it).
check( 3 === IARF_Public_Equivalents_V1::REVISION, 'the vendored helper is contract v1 revision 3' );
check( array( 'hreflang' => 'en', 'html_lang' => 'en-GB', 'og_locale' => 'en_GB', 'label' => 'English' ) === IARF_Public_Equivalents_V1::language_meta( 'en' ), 'English is the site\'s English: html lang en-GB, Open Graph en_GB, hreflang en' );
check(
	IARF_PUBLIC_EQUIVALENTS_V1_SHA256 === hash_file( 'sha256', dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/equivalents-v1/class-public-equivalents-v1.php' ),
	'the vendored helper is not the pinned shared copy'
);
check( iarf_network_equivalents_helper_ready(), 'a loaded v1 helper must enable the feature' );

// A helper below REVISION 1 switches every feature off.
$gate_script = 'define("ABSPATH", __DIR__);'
	. 'class IARF_Public_Equivalents_V1 { const REVISION = 0; }'
	. 'function add_action() {} function add_filter() {}'
	. 'require ' . var_export( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php', true ) . ';'
	. 'echo iarf_network_equivalents_helper_ready() ? "on" : "off";';
$gate_output = array();
exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $gate_script ) . ' 2>&1', $gate_output, $gate_status );
check( 0 === $gate_status && 'off' === implode( '', $gate_output ), 'a helper below REVISION 1 must disable the feature' );

// A missing vendored helper must not fatal the include: the file alone (no
// equivalents-v1/) loads and reports not ready, so a partial deploy turns the
// feature off instead of failing every request.
$isolated_dir = sys_get_temp_dir() . '/iarf-course-equivalents-' . bin2hex( random_bytes( 6 ) );
mkdir( $isolated_dir );
$isolated_copy = $isolated_dir . '/course-equivalents.php';
copy( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php', $isolated_copy );
$missing_script = 'define("ABSPATH", __DIR__);'
	. 'function add_action() {} function add_filter() {}'
	. 'require ' . var_export( $isolated_copy, true ) . ';'
	. 'echo iarf_network_equivalents_helper_ready() ? "on" : "off";';
$missing_output = array();
exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $missing_script ) . ' 2>&1', $missing_output, $missing_status );
unlink( $isolated_copy );
rmdir( $isolated_dir );
check( 0 === $missing_status && 'off' === implode( '', $missing_output ), 'a missing vendored helper must load without a fatal and report not ready' );

/* ---------------------------------------------------------------- 2. resolver */

reset_request();
check( array( 'de' => home_url( '/de/network/courses/test-course/' ), 'pl' => home_url( '/pl/network/courses/test-course/' ) ) === iarf_network_course_equivalents( $main ), 'the launch set should produce prefixed equivalents' );

reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array();
check( array() === iarf_network_course_equivalents( $main ), 'an empty launch set must have no equivalents' );

reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl' );
$GLOBALS['iarf_test_registry'] = array( 'en' );
check( array() === iarf_network_course_equivalents( $main ), 'a language absent from the registry must not be offered' );
$GLOBALS['iarf_test_registry'] = array( 'en', 'pl', 'de' );

// The site filter is authoritative over the option.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'de' );
add_filter( 'iarf_public_content_languages', static function () { return array( 'pl' ); } );
check( array( 'pl' ) === iarf_network_public_content_languages(), 'the site filter must be authoritative' );

// Public localized reads off, then enabled by the per-course canary.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array();
check( array() === iarf_network_course_equivalents( $main ), 'public localized reads off must not leak an equivalent' );
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array( 41 );
check( array( 'pl' => home_url( '/pl/network/courses/test-course/' ) ) === iarf_network_course_equivalents( $main ), 'the per-course canary must enable public read equivalents' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );

// Production canary.
reset_request();
$GLOBALS['iarf_test_snapshots'][41]->title = '[PROD CANARY] Course 41';
check( array() === iarf_network_course_equivalents( $main ), 'a production canary must not have equivalents' );
$GLOBALS['iarf_test_snapshots'][41]->title = 'Course 41';

// Overview not viewable.
reset_request();
$GLOBALS['iarf_test_overview_ok'] = false;
check( array() === iarf_network_course_equivalents( $main ), 'a course whose overview is not public must not have equivalents' );
$GLOBALS['iarf_test_overview_ok'] = true;

// A prefix language equal to the source language is skipped.
reset_request();
$polish = seed_course( 42, 'polish-course', 'pl' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl' );
check( array() === iarf_network_course_equivalents( $polish ), 'the source language must never be an equivalent' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );

// No translated session.
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl', false ),
);
reset_request();
check( ! array_key_exists( 'pl', iarf_network_course_equivalents( $main ) ), 'a target without a translated session must not be offered' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);

// Fallback resolution.
$GLOBALS['iarf_test_enrich'][41]['de']['fallback'] = true;
reset_request();
check(
	array( 'pl' => home_url( '/pl/network/courses/test-course/' ) ) === iarf_network_course_equivalents( $main ),
	'a fallback resolution must not count as an equivalent'
);
$GLOBALS['iarf_test_enrich'][41]['de']['fallback'] = false;

// Launch order.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );
check(
	array( 'de', 'pl' ) === array_keys( iarf_network_course_equivalents( $main ) ),
	'equivalents must follow the prefix language order, not the option order'
);

// Memoised per request and course.
reset_request();
iarf_network_course_equivalents( $main );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
check( array() !== iarf_network_course_equivalents( $main ), 'the resolver must be memoised for the request' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';

// The cheap gate comes before the snapshot read.
reset_request();
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array();
check( array() === iarf_network_course_equivalents( $main ), 'public reads off must still resolve nothing' );
check( 0 === $GLOBALS['iarf_test_snapshot_reads'], 'public reads off must not read the published snapshot' );
check( 0 === $GLOBALS['iarf_test_enrich_calls'], 'public reads off must not enrich the course' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';

// One translated language costs one enrich call.
reset_request();
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
);
check(
	array( 'pl' => home_url( '/pl/network/courses/test-course/' ) ) === iarf_network_course_equivalents( $main ),
	'a course translated into one launch language must still offer it'
);
check( 1 === $GLOBALS['iarf_test_enrich_calls'], 'one translated language must cost one enrich call' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);
reset_request();
iarf_network_course_equivalents( $main );
check( 2 === $GLOBALS['iarf_test_enrich_calls'], 'two translated languages must cost one probe and one confirming call' );
check( 0 === $GLOBALS['iarf_test_course_reads'], 'the resolver must not build a course projection per course' );
check( 1 === $GLOBALS['iarf_test_snapshot_reads'], 'a course without attached records must read its published revision once' );

// Each answer is cached per course, published revision and language.
reset_request();
iarf_network_course_equivalents( $main );
$group = iarf_network_course_equivalent_cache_group();
check( '41:1:pl' === iarf_network_course_equivalent_cache_key( 41, 1, 'pl' ), 'the cache key must name the course, its published revision and the language' );
check( 1 === ( $GLOBALS['iarf_test_object_cache'][ $group ]['41:1:pl'] ?? null ) && 1 === ( $GLOBALS['iarf_test_object_cache'][ $group ]['41:1:de'] ?? null ), 'each translated language must be cached for the published revision' );
// The next request, with a warm object cache: no read, whatever the records say now.
unset( $GLOBALS['iarf_network_equivalents_cache'] );
$GLOBALS['iarf_test_snapshot_reads'] = 0;
$GLOBALS['iarf_test_enrich_calls']   = 0;
$GLOBALS['iarf_test_enrich'][41]['rows'] = array( array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ) );
check( array( 'de', 'pl' ) === array_keys( iarf_network_course_equivalents( $main ) ), 'a warm cache must answer for the same published revision' );
check( 0 === $GLOBALS['iarf_test_snapshot_reads'] && 0 === $GLOBALS['iarf_test_enrich_calls'], 'a warm cache must not read the published records' );
// A new publication moves the revision pointer, so the key changes.
unset( $GLOBALS['iarf_network_equivalents_cache'] );
$main->published_revision_id = 2;
check( array() === iarf_network_course_equivalents( $main ), 'a new published revision must be decided afresh' );
check( 1 === $GLOBALS['iarf_test_snapshot_reads'], 'a new published revision must read its records once' );
check( 0 === ( $GLOBALS['iarf_test_object_cache'][ $group ]['41:2:pl'] ?? null ), 'the new revision must be cached under its own key' );
$main->published_revision_id = 1;
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);

// A list item carries its published records: no read at all.
reset_request();
$list_item = clone $main;
$list_item->_iarf_published_languages = array( array( 'language' => 'en', 'source' => true ) );
check( array( 'de', 'pl' ) === array_keys( iarf_network_course_equivalents( $list_item ) ), 'a list item must be decided from its own published records' );
check( 0 === $GLOBALS['iarf_test_snapshot_reads'], 'a list item must not read its published revision again' );

// A failed read is not cached; a course without a published revision has none.
reset_request();
$unpublished = clone $main;
$unpublished->id = 49;
check( array() === iarf_network_course_equivalents( $unpublished ), 'a course whose published records cannot be read must have no equivalents' );
check( array() === ( $GLOBALS['iarf_test_object_cache'][ $group ] ?? array() ), 'a failed read must not be cached' );
reset_request();
$unpublished->published_revision_id = 0;
check( array() === iarf_network_course_equivalents( $unpublished ) && 0 === $GLOBALS['iarf_test_snapshot_reads'], 'a course without a published revision must not be read' );

/* ---------------------------------------------------------------- 3. prefixed routing */

/** Apply the request filter to a prefixed overview request. */
function prefixed_request( string $uri, array $get = array() ): array {
	$_SERVER['REQUEST_URI'] = $uri;
	$_GET                   = $get;
	return (array) apply_filters( 'request', array( 'iarf_network_app' => '1' ) );
}

reset_request();
$vars = prefixed_request( '/pl/network/courses/test-course/' );
check( ! iarf_network_is_prefixed_not_found(), 'an existing equivalent must not be a prefixed 404' );
check( array( 'iarf_network_app' => '1' ) === $vars, 'a valid prefixed overview must keep its query vars' );
iarf_network_handle_prefixed_course_request();
check( 'pl' === iarf_network_content_language(), 'an existing equivalent must be accepted' );
check( array() === $GLOBALS['iarf_test_status'], 'a valid prefixed overview must not set a status' );
check( array() === $GLOBALS['iarf_test_redirects'], 'a valid prefixed overview must not redirect' );

// Missing equivalent: a real 404 decided before templates run.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'de' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array( translated_row( 'en' ) );
$vars = prefixed_request( '/pl/network/courses/test-course/' );
check( array( 'error' => '404' ) === $vars, 'a prefixed route without an equivalent must become a 404' );
check( iarf_network_is_prefixed_not_found(), 'the prefixed 404 must be recorded for the request' );
check( ! array_key_exists( 'iarf_network_app', $vars ), 'the prefixed 404 must not keep the app query var' );
// WP_Query turns the error query var into is_404() and a 404 status.
$GLOBALS['wp_query']->query_vars = $vars;
check( '404' === get_query_var( 'error' ), 'the prefixed 404 must reach the main query as error=404' );
check( null === iarf_network_content_language(), 'a rejected prefixed route must not publish a content language' );
iarf_network_handle_prefixed_course_request();
check( null === iarf_network_content_language(), 'the rejected route must stay rejected in template_redirect' );
check( array() === $GLOBALS['iarf_test_redirects'], 'a missing equivalent must not redirect' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);

// Unknown slug.
reset_request();
/** Where a prefixed request is sent, as [address, status]. */
function prefixed_redirect( string $uri ): array {
	reset_request();
	prefixed_request( $uri );
	try {
		iarf_network_handle_prefixed_course_request();
	} catch ( Iarf_Test_Redirect $redirect ) {
		return array( $redirect->location, $redirect->status );
	}
	return array();
}
check( array( home_url( '/network/courses/not-a-course/' ), 302 ) === prefixed_redirect( '/pl/network/courses/not-a-course/' ), 'an unknown prefixed slug must go to the bare address, which answers for it' );

// A course everyone may open that is not translated: the page is in the language, the course as written.
reset_request();
$GLOBALS['iarf_test_enrich'][41]['rows'] = array( translated_row( 'en' ) );
foreach ( array( '/pl/network/courses/test-course/', '/pl/network/courses/test-course/content/session-one/' ) as $uri ) {
	reset_request();
	check( array( 'iarf_network_app' => '1' ) === prefixed_request( $uri ), 'an untranslated course must not be a 404: ' . $uri );
	iarf_network_handle_prefixed_course_request();
	check( 'pl' === iarf_network_content_language(), 'an untranslated course must be served in the prefix language: ' . $uri );
	check( null === iarf_network_prefixed_lms_decision()['equivalent'], 'an untranslated course must not claim an equivalent: ' . $uri );
}
check( home_url( '/network/courses/test-course/' ) === iarf_lms_catalogue_course_url( $main ), 'search engines keep the bare address of an untranslated course' );
check( home_url( '/pl/network/courses/test-course/' ) === iarf_lms_catalogue_course_url( $main, true ), 'readers of the prefixed catalogue stay in its language' );
$GLOBALS['iarf_test_overview_ok'] = false;
check( array( home_url( '/network/courses/test-course/' ), 302 ) === prefixed_redirect( '/pl/network/courses/test-course/' ), 'a course that is not open to everyone must answer as an unknown one does' );
$GLOBALS['iarf_test_overview_ok'] = true;
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);

// A slug that starts with `register` cannot claim the shell.
reset_request();
check( false === iarf_network_request_is_register_shell(), 'a bare path is not the register shell' );
$_SERVER['REQUEST_URI'] = '/register/';
check( iarf_network_request_is_register_shell(), 'the register path must still be detected' );
reset_request();
prefixed_request( '/pl/network/courses/register-nowhere/' );
check( false === iarf_network_request_is_register_shell(), 'a course address must not be taken for the register shell' );

// Whole segments only: a page whose slug starts with a route name stays a page.
foreach ( array(
	array( '/network', 'network', true ),
	array( '/network/', 'network', true ),
	array( '/network/members/x', 'network', true ),
	array( '/pl/network/activity', 'network', true ),
	array( '/network-guide/', 'network', false ),
	array( '/networking', 'network', false ),
	array( '/pl/network-guide/', 'network', false ),
	array( '/events/event/network-day/', 'network', false ),
	array( '/news/network/', 'network', false ),
	array( '/register', 'register', true ),
	array( '/pl/register/', 'register', true ),
	array( '/register-now-for-the-congress/', 'register', false ),
	array( '/2027/01/register-now/', 'register', false ),
	array( '/xx/register/', 'register', false ),
) as list( $path, $segment, $expected ) ) {
	check( $expected === iarf_network_path_is_route( $path, $segment ), 'a route is a whole first segment, bare or prefixed: ' . $path );
}
reset_request();
$_SERVER['REQUEST_URI'] = '/register-now-for-the-congress/';
check( false === iarf_network_request_is_register_shell(), 'a post whose slug starts with register must not become the register shell' );
reset_request();
$_SERVER['REQUEST_URI'] = '/about/?from=/register';
check( false === iarf_network_request_is_register_shell(), 'a query string must not make a page the register shell' );

// WordPress also matches the decoded path: an encoded prefix reaches the
// prefixed rule without being the prefixed route, and must still be a 404.
foreach ( array( '/p%6C/network/courses/register-day/', '/pl/network/%63ourses/test-course/?r=/register' ) as $encoded ) {
	reset_request();
	$GLOBALS['wp'] = (object) array( 'matched_rule' => '^(de|hi|hu|ja|nl|pl)/network/courses/([^/]+)/?$' );
	$vars = prefixed_request( $encoded );
	check( array( 'error' => '404' ) === $vars, 'an encoded prefixed course path must be a 404: ' . $encoded );
	check( false === iarf_network_request_is_register_shell(), 'an encoded prefixed course path must not become the register shell: ' . $encoded );
	iarf_network_handle_prefixed_course_request();
	check( null === iarf_network_content_language(), 'an encoded prefixed course path must not publish a language: ' . $encoded );
}
reset_request();
$GLOBALS['wp'] = (object) array( 'matched_rule' => '^network(?:/(.*))?$' );
check( array( 'iarf_network_app' => '1' ) === prefixed_request( '/network/courses/test-course/' ), 'the bare app rule must pass through' );
check( '^(de|hi|hu|ja|nl|pl)/network/courses/([^/]+)/?$' === iarf_network_prefixed_course_rule(), 'the registered rule and the 404 check must share one string' );

// The plugin bootstrap applies that veto at every register check (it is not
// loadable in this harness, so the wiring is pinned here).
$bootstrap = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
check(
	4 <= substr_count( $bootstrap, 'iarf_network_request_is_register_shell()' ),
	'every register check in the plugin bootstrap must use the prefixed-404 veto'
);
check(
	0 === preg_match( "#strpos\\([^;]*'/(?:network|register)'#", $bootstrap ),
	'the plugin bootstrap must not detect Network routes by substring'
);

// Numeric legacy identifier 301s to the current slug.
reset_request();
try {
	prefixed_request( '/pl/network/courses/41/' );
	iarf_network_handle_prefixed_course_request();
	check( false, 'a numeric prefixed identifier must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 301 === $redirect->status, 'the numeric prefixed redirect must be permanent' );
	check(
		home_url( '/pl/network/courses/test-course/' ) === $redirect->location,
		'the numeric prefixed redirect must use the current slug equivalent'
	);
}

// An old or mixed-case slug 301s once it resolves.
reset_request();
try {
	prefixed_request( '/pl/network/courses/Test-Course/' );
	iarf_network_handle_prefixed_course_request();
	check( false, 'an old prefixed slug must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check(
		home_url( '/pl/network/courses/test-course/' ) === $redirect->location,
		'an old prefixed slug must redirect to the current slug equivalent'
	);
}

// An old slug redirect keeps query arguments exactly.
reset_request();
try {
	prefixed_request( '/pl/network/courses/Test-Course/?ref=a%26b', array( 'ref' => 'a&b' ) );
	iarf_network_handle_prefixed_course_request();
	check( false, 'an old prefixed slug must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check(
		home_url( '/pl/network/courses/test-course/' ) . '?ref=a%26b' === $redirect->location,
		'an old-slug redirect must keep query arguments encoded exactly once'
	);
}

// A numeric identifier without an equivalent is a 404, not an invented URL.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'de' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array( translated_row( 'en' ) );
$vars = prefixed_request( '/pl/network/courses/41/' );
check( array( 'error' => '404' ) === $vars, 'a legacy prefixed identifier without an equivalent must be a 404' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);

// A non-Latin slug stored percent-encoded is served, never redirected.
$GLOBALS['iarf_test_enrich'][43] = array(
	'rows' => array(
		array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
		translated_row( 'pl' ),
	),
	'pl' => array( 'resolved' => 'pl', 'fallback' => false, 'title' => 'Kurs japoński' ),
);
$japanese = seed_course( 43, '%e6%97%a5%e6%9c%ac' );
reset_request();
$vars = prefixed_request( '/pl/network/courses/%e6%97%a5%e6%9c%ac/' );
check( array( 'iarf_network_app' => '1' ) === $vars, 'a non-Latin prefixed overview must not 404' );
iarf_network_handle_prefixed_course_request();
check( 'pl' === iarf_network_content_language(), 'a non-Latin prefixed overview must be accepted' );
check( array() === $GLOBALS['iarf_test_redirects'], 'a non-Latin prefixed overview must not redirect' );

// Its numeric identifier 301s once to that equivalent, and the equivalent
// itself is an accepted 200 rather than another redirect.
$equivalent = iarf_network_course_equivalent_url( $japanese, 'pl' );
check( null !== $equivalent, 'a non-Latin course must resolve an equivalent' );
reset_request();
try {
	prefixed_request( '/pl/network/courses/43/' );
	iarf_network_handle_prefixed_course_request();
	check( false, 'a numeric non-Latin identifier must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 301 === $redirect->status, 'the non-Latin redirect must be permanent' );
	check( $equivalent === $redirect->location, 'the numeric identifier must redirect to the equivalent' );
	check(
		'/pl/network/courses/日本/' === rawurldecode( (string) wp_parse_url( $redirect->location, PHP_URL_PATH ) ),
		'the redirect must be single-encoded and readable once decoded'
	);
	check( false === strpos( $redirect->location, '%25' ), 'the redirect must never double-encode the slug' );
}
reset_request();
$vars = prefixed_request( (string) wp_parse_url( (string) $equivalent, PHP_URL_PATH ) );
iarf_network_handle_prefixed_course_request();
check( 'pl' === iarf_network_content_language(), 'the redirect target must be served, not redirected again' );
check( array() === $GLOBALS['iarf_test_redirects'], 'the redirect target must not redirect to itself' );

/* ---------------------------------------------------------------- 3b. query vars are ignored */

/** Mirror WP::register_globals(), which copies every query var into $GLOBALS. */
function register_query_globals( array $vars ): void {
	foreach ( $vars as $key => $value ) {
		$GLOBALS[ $key ] = $value;
	}
}

// A bad language on a normal page changes nothing.
reset_request();
$_SERVER['REQUEST_URI'] = '/?iarf_network_content_language=zz';
$_GET = array( 'iarf_network_content_language' => 'zz' );
$vars = (array) apply_filters( 'request', array() );
check( array() === $vars, 'a stray content-language query var must not change a normal page' );
check( ! iarf_network_is_prefixed_not_found(), 'a stray query var must not be a prefixed 404' );
register_query_globals( $_GET );
iarf_network_handle_prefixed_course_request();
check( null === iarf_network_content_language(), 'a stray query var must not publish a content language' );

// A valid pair on the bare overview and on a sub-route changes nothing.
// WordPress merges these $_GET values into the query vars, so they are passed
// in exactly as it would.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/';
$_GET = array( 'iarf_network_content_language' => 'de', 'iarf_network_course_slug' => 'test-course' );
$bare_vars = array( 'iarf_network_app' => '1', 'iarf_network_content_language' => 'de', 'iarf_network_course_slug' => 'test-course' );
check( $bare_vars === apply_filters( 'request', $bare_vars ), 'the bare overview must keep its query vars' );
register_query_globals( $bare_vars );
iarf_network_handle_prefixed_course_request();
check( null === iarf_network_content_language(), 'the bare overview must ignore a valid query-var pair' );

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/content/session-one/';
$_GET = array( 'iarf_network_content_language' => 'de', 'iarf_network_course_slug' => 'test-course' );
$sub_vars = array( 'iarf_network_app' => '1', 'iarf_network_content_language' => 'de', 'iarf_network_course_slug' => 'test-course' );
$vars = (array) apply_filters( 'request', $sub_vars );
check( $sub_vars === $vars, 'a sub-route must stay untouched' );
register_query_globals( $sub_vars );
iarf_network_handle_prefixed_course_request();
check( null === iarf_network_content_language(), 'a sub-route must ignore a valid query-var pair' );

// The path wins over conflicting query vars on the real prefixed overview.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
$_GET = array( 'iarf_network_content_language' => 'de', 'iarf_network_course_slug' => 'ignore-me' );
$prefixed_vars = array( 'iarf_network_app' => '1', 'iarf_network_content_language' => 'de', 'iarf_network_course_slug' => 'ignore-me' );
check( $prefixed_vars === apply_filters( 'request', $prefixed_vars ), 'a valid prefixed overview must keep its query vars' );
register_query_globals( $prefixed_vars );
iarf_network_handle_prefixed_course_request();
check( 'pl' === iarf_network_content_language(), 'the path language must win over the query var' );

/* ---------------------------------------------------------------- 3c. catalogue, learner sub-routes, members-only paths */

check( '^(de|hi|hu|ja|nl|pl)/network/courses/?$' === iarf_network_prefixed_catalogue_rule(), 'the catalogue rule must use the prefix table' );
check( '^(de|hi|hu|ja|nl|pl)/network/courses/([^/]+)/(.+?)/?$' === iarf_network_prefixed_course_subroute_rule(), 'the sub-route rule must use the prefix table' );

// The catalogue is served in every launched language while public reads are on.
foreach ( array( '/pl/network/courses/' => 'pl', '/pl/network/courses' => 'pl', '/de/network/courses/' => 'de' ) as $uri => $language ) {
	reset_request();
	$vars = prefixed_request( $uri );
	check( array( 'iarf_network_app' => '1' ) === $vars, 'a launched prefixed catalogue must keep its query vars: ' . $uri );
	iarf_network_handle_prefixed_course_request();
	check( $language === iarf_network_content_language(), 'a launched prefixed catalogue must be accepted: ' . $uri );
	check( array() === $GLOBALS['iarf_test_redirects'], 'a prefixed catalogue must not redirect: ' . $uri );
	check( iarf_lms_is_public_catalogue_route(), 'an accepted prefixed catalogue must be the catalogue route: ' . $uri );
	check( home_url( '/' . $language . '/network/courses/' ) === iarf_network_catalogue_url(), 'an accepted request must link its own catalogue: ' . $uri );
}

// A prefix language outside the launch set has no catalogue.
reset_request();
$vars = prefixed_request( '/hu/network/courses/' );
check( array( 'error' => '404' ) === $vars, 'a prefixed catalogue outside the launch set must be a 404' );
iarf_network_handle_prefixed_course_request();
check( null === iarf_network_content_language(), 'a rejected prefixed catalogue must not publish a language' );
check( ! iarf_lms_is_public_catalogue_route(), 'a rejected prefixed catalogue must not be the catalogue route' );
check( home_url( '/network/courses/' ) === iarf_network_catalogue_url(), 'a request without an accepted prefix must link the bare catalogue' );

// A per-course canary does not open the catalogue: it lists every course.
reset_request();
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array( 41 );
check( array( 'error' => '404' ) === prefixed_request( '/pl/network/courses/' ), 'a prefixed catalogue must need public reads for the site' );
check( array() === iarf_network_prefixed_catalogue_urls(), 'no catalogue equivalents without public reads for the site' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array();

// An encoded prefix reaches the catalogue rule without being the route.
reset_request();
$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_catalogue_rule() );
check( array( 'error' => '404' ) === prefixed_request( '/p%6C/network/courses/' ), 'an encoded prefixed catalogue path must be a 404' );

// Learner tabs and session pages follow the overview's equivalent.
foreach ( array(
	'/pl/network/courses/test-course/content/',
	'/pl/network/courses/test-course/content/session-one/',
	'/pl/network/courses/test-course/about/',
	'/pl/network/courses/test-course/resources',
	'/pl/network/courses/test-course/contributors/',
	'/pl/network/courses/test-course/discussion/',
	'/pl/network/courses/test-course/notifications/',
	'/pl/network/courses/test-course/progress/',
	'/de/network/courses/test-course/content/materials/',
	'/pl/network/courses/%e6%97%a5%e6%9c%ac/content/%e5%85%a5%e9%96%80/',
	// A course text's own page, as the app writes it: withRoutePrefix() of courseTextPath()
	// (frontend/tests/prefixed-routes.test.ts classifies these same paths).
	'/pl/network/courses/test-course/content/session-one/text/7/',
	'/de/network/courses/test-course/content/session-one/text/7',
	'/pl/network/courses/test-course/content/session-one/text/1234567890123456789/',
	'/pl/network/courses/%e6%97%a5%e6%9c%ac/content/%e5%85%a5%e9%96%80/text/7/',
) as $uri ) {
	reset_request();
	$vars = prefixed_request( $uri );
	check( array( 'iarf_network_app' => '1' ) === $vars, 'a prefixed learner sub-route must keep its query vars: ' . $uri );
	check( ! iarf_network_is_prefixed_not_found(), 'a prefixed learner sub-route must not be a 404: ' . $uri );
	iarf_network_handle_prefixed_course_request();
	check( substr( $uri, 1, 2 ) === iarf_network_content_language(), 'a prefixed learner sub-route must be accepted: ' . $uri );
	check( array() === $GLOBALS['iarf_test_redirects'], 'a prefixed learner sub-route must not redirect: ' . $uri );
}

// Exactly when the overview would be a 404, so is each sub-route; unknown
// paths below a course are 404s too.
foreach ( array(
	'/hu/network/courses/test-course/content/',
	'/pl/network/courses/test-course/unknown-tab/',
	'/pl/network/courses/test-course/about/extra/',
	'/pl/network/courses/test-course/content/a/b/',
	'/pl/network/courses/test-course/Content/',
	'/pl/network/courses/test-course/content/session-one/text/0/',
	'/pl/network/courses/test-course/content/session-one/text/07/',
	'/pl/network/courses/test-course/content/session-one/text/abc/',
	'/pl/network/courses/test-course/content/session-one/text/12345678901234567890/',
	'/pl/network/courses/test-course/content/session-one/text/7/extra/',
	'/pl/network/courses/test-course/content/session-one/texts/7/',
	'/pl/network/courses/test-course/about/session-one/text/7/',
	'/hu/network/courses/test-course/content/session-one/text/7/',
) as $uri ) {
	reset_request();
	check( array( 'error' => '404' ) === prefixed_request( $uri ), 'this prefixed course path must be a 404: ' . $uri );
	iarf_network_handle_prefixed_course_request();
	check( null === iarf_network_content_language(), 'a prefixed 404 must not publish a language: ' . $uri );
	check( array() === $GLOBALS['iarf_test_redirects'], 'a prefixed 404 must not redirect: ' . $uri );
}
check( array( home_url( '/network/courses/not-a-course/content/session-one/' ), 302 ) === prefixed_redirect( '/pl/network/courses/not-a-course/content/session-one/' ), 'a page of an unknown course must go to its bare address' );
reset_request();
$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_course_subroute_rule() );
check( array( 'error' => '404' ) === prefixed_request( '/p%6C/network/courses/test-course/content/' ), 'an encoded prefixed sub-route must be a 404' );

// An old slug or numeric identifier 301s to the equivalent with the rest of
// the path and the query.
foreach ( array(
	'/pl/network/courses/41/content/session-one/' => '/pl/network/courses/test-course/content/session-one/',
	'/pl/network/courses/Test-Course/discussion' => '/pl/network/courses/test-course/discussion/',
) as $uri => $target ) {
	reset_request();
	try {
		prefixed_request( $uri . '?ref=a%26b', array( 'ref' => 'a&b', 'lang' => 'de' ) );
		iarf_network_handle_prefixed_course_request();
		check( false, 'an old prefixed sub-route slug must redirect: ' . $uri );
	} catch ( Iarf_Test_Redirect $redirect ) {
		check( 301 === $redirect->status, 'the sub-route slug redirect must be permanent: ' . $uri );
		check( home_url( $target ) . '?ref=a%26b' === $redirect->location, 'the sub-route slug redirect must keep the path and query: ' . $uri );
	}
}

// Members-only paths leave the prefix for the same bare path; the course's
// work and students pages keep the content language as ?lang.
foreach ( array(
	'/pl/network/courses/create'                    => '/network/courses/create',
	'/pl/network/courses/create/'                   => '/network/courses/create/',
	'/pl/network/courses/test-course/edit/'         => '/network/courses/test-course/edit/',
	'/pl/network/courses/test-course/manage'        => '/network/courses/test-course/manage',
	'/pl/network/courses/test-course/manage/content/' => '/network/courses/test-course/manage/content/',
	'/pl/network/courses/test-course/work/'         => '/network/courses/test-course/work/?lang=pl',
	'/pl/network/courses/test-course/work/12/'      => '/network/courses/test-course/work/12/?lang=pl',
	'/pl/network/courses/test-course/students/'     => '/network/courses/test-course/students/?lang=pl',
	'/de/network/courses/test-course/students'      => '/network/courses/test-course/students?lang=de',
	'/pl/network/courses/not-a-course/manage/'      => '/network/courses/not-a-course/manage/',
) as $uri => $bare ) {
	reset_request();
	$vars = prefixed_request( $uri );
	check( array( 'iarf_network_app' => '1' ) === $vars, 'a members-only prefixed path must not be a 404: ' . $uri );
	try {
		iarf_network_handle_prefixed_course_request();
		check( false, 'a members-only prefixed path must redirect: ' . $uri );
	} catch ( Iarf_Test_Redirect $redirect ) {
		check( 301 === $redirect->status, 'the members-only redirect must be permanent: ' . $uri );
		check( home_url( $bare ) === $redirect->location, 'the members-only redirect must keep the bare path: ' . $uri );
	}
	check( null === iarf_network_content_language(), 'a members-only path must not publish a language: ' . $uri );
}
reset_request();
try {
	prefixed_request( '/pl/network/courses/test-course/manage/translations/?language=pl&lang=pl', array( 'language' => 'pl', 'lang' => 'pl' ) );
	iarf_network_handle_prefixed_course_request();
	check( false, 'a members-only prefixed path with a query must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( home_url( '/network/courses/test-course/manage/translations/' ) . '?language=pl' === $redirect->location, 'the members-only redirect must keep the query but drop lang' );
}
reset_request();
try {
	prefixed_request( '/pl/network/courses/test-course/work/12/?step=2&lang=de', array( 'step' => '2', 'lang' => 'de' ) );
	iarf_network_handle_prefixed_course_request();
	check( false, 'a prefixed work page with a query must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( home_url( '/network/courses/test-course/work/12/' ) . '?lang=pl&step=2' === $redirect->location, 'the work hand-off must merge the prefix language into the query' );
}
reset_request();
check( array( 'error' => '404' ) === prefixed_request( '/hu/network/courses/test-course/manage/' ), 'a members-only path under an unlaunched prefix must be a 404' );

/* ---------------------------------------------------------------- 4. ?lang redirects */

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl&x=1';
$_GET = array( 'lang' => 'pl', 'x' => '1' );
try {
	iarf_network_redirect_legacy_course_language();
	check( false, 'a bare ?lang equivalent must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 301 === $redirect->status, 'the ?lang redirect must be permanent' );
	check(
		home_url( '/pl/network/courses/test-course/' ) . '?x=1' === $redirect->location,
		'the ?lang redirect must keep other query arguments'
	);
}

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=en';
$_GET = array( 'lang' => 'en' );
try {
	iarf_network_redirect_legacy_course_language();
	check( false, 'a source-language ?lang must redirect to the bare URL' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( home_url( '/network/courses/test-course/' ) === $redirect->location, 'the source-language redirect must drop ?lang' );
}

reset_request();
$GLOBALS['iarf_test_logged_in'] = true;
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl';
$_GET = array( 'lang' => 'pl' );
iarf_network_redirect_legacy_course_language();
check( array() === $GLOBALS['iarf_test_redirects'], 'a logged-in course reader must not be redirected' );

reset_request();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl';
$_GET = array( 'lang' => 'pl' );
iarf_network_redirect_legacy_course_language();
check( array() === $GLOBALS['iarf_test_redirects'], 'a POST must not be redirected' );

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/content/session-one/?lang=pl';
$_GET = array( 'lang' => 'pl' );
iarf_network_redirect_legacy_course_language();
check( array() === $GLOBALS['iarf_test_redirects'], 'a course sub-route must not be redirected' );

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=de';
$_GET = array( 'lang' => 'de' );
$GLOBALS['iarf_test_enrich'][41]['de']['fallback'] = true;
iarf_network_redirect_legacy_course_language();
check( array() === $GLOBALS['iarf_test_redirects'], 'a ?lang without an equivalent must stay in place' );
$GLOBALS['iarf_test_enrich'][41]['de']['fallback'] = false;

// A non-Latin stored slug also redirects from its legacy ?lang URL.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/%e6%97%a5%e6%9c%ac/?lang=pl';
$_GET = array( 'lang' => 'pl' );
try {
	iarf_network_redirect_legacy_course_language();
	check( false, 'a legacy ?lang request for a non-Latin slug must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 301 === $redirect->status, 'the non-Latin ?lang redirect must be permanent' );
	check(
		iarf_network_course_equivalent_url( $japanese, 'pl' ) === $redirect->location,
		'the non-Latin ?lang redirect must use the prefixed equivalent'
	);
}

// Query arguments survive exactly: separators, fragments and arrays.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl&ref=a%26b&note=%23top&tag%5B%5D=one&tag%5B%5D=two';
$_GET = array(
	'lang' => 'pl',
	'ref'  => 'a&b',
	'note' => '#top',
	'tag'  => array( 'one', 'two' ),
);
try {
	iarf_network_redirect_legacy_course_language();
	check( false, 'a ?lang redirect with query arguments must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	$query = (string) wp_parse_url( $redirect->location, PHP_URL_QUERY );
	parse_str( $query, $parsed );
	check( 'a&b' === ( $parsed['ref'] ?? null ), 'a ?lang redirect must keep an encoded ampersand in a value' );
	check( '#top' === ( $parsed['note'] ?? null ), 'a ?lang redirect must not turn an encoded hash into a fragment' );
	// WordPress build_query() flattens numeric keys ('tag0'), but the values
	// must survive instead of being dropped.
	check( 'one' === ( $parsed['tag0'] ?? null ) && 'two' === ( $parsed['tag1'] ?? null ), 'a ?lang redirect must keep array arguments' );
	check( ! str_contains( $redirect->location, '#top' ), 'a ?lang redirect must not emit a fragment' );
}

/* ---------------------------------------------------------------- 5. SEO documents */

$bare_url = home_url( '/network/courses/test-course/' );

// The public course lookup must prefer the prefix language over ?lang.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/?lang=de';
$_GET = array( 'lang' => 'de' );
iarf_network_set_content_language( 'pl' );
$looked_up = iarf_get_current_public_course_for_seo();
check( is_object( $looked_up ) && 'Kurs testowy' === $looked_up->title, 'the public lookup must resolve the prefix language' );
check( 'pl' === $looked_up->resolved_language, 'the public lookup must ignore ?lang on a prefixed request' );

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/';
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( $bare_url === $document['canonical'], 'the bare overview canonical must be the bare URL' );
check( false === $document['robots']['noindex'], 'the bare source overview must be indexable' );
check( 'Course 41' === $document['title'], 'the bare branch must set title' );
check( 'Course 41 – IARF' === $document['document_title'], 'the bare branch must set document_title' );
check(
	array( 'en', 'de', 'pl', 'x-default' ) === array_keys( $document['alternates'] ) && 'x-default' === array_key_last( $document['alternates'] ),
	'alternates must list the source first, then equivalents, then x-default'
);
check( $bare_url === $document['alternates']['en'], 'the source alternate must be the bare URL' );
check( home_url( '/pl/network/courses/test-course/' ) === $document['alternates']['pl'], 'the equivalent alternate must be prefixed' );
check( 'en_GB' === $document['og_locale'], 'the bare branch must use the source Open Graph locale' );

// No ?lang alternates at all: a query variant is never an alternate.
check( ! str_contains( (string) wp_json_encode_safe( $document['alternates'] ), 'lang=' ), 'alternates must not contain ?lang URLs' );

// Non-source ?lang is noindex, keeps the bare canonical and still carries the
// alternates the language control needs.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl';
$_GET = array( 'lang' => 'pl' );
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( true === $document['robots']['noindex'], 'a non-source ?lang must be noindex' );
check( $bare_url === $document['canonical'], 'a ?lang request must keep the bare canonical' );
check( isset( $document['alternates'] ), 'a noindex course overview variant must keep its alternates' );
check(
	$bare_url === ( $document['alternates']['en'] ?? null )
	&& home_url( '/pl/network/courses/test-course/' ) === ( $document['alternates']['pl'] ?? null )
	&& home_url( '/de/network/courses/test-course/' ) === ( $document['alternates']['de'] ?? null ),
	'a noindex course overview variant must list the equivalents as alternates'
);
check( ! str_contains( (string) wp_json_encode_safe( $document['alternates'] ), 'lang=' ), 'a noindex course overview variant must not print ?lang alternates' );

// A ?lang the course has no version in falls back to the source: still noindex,
// and the control still links the versions that exist.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=fr';
$_GET = array( 'lang' => 'fr' );
$main_fallback                = clone $main;
$main_fallback->fallback_used = true;
$document = iarf_lms_build_course_seo_document( base_document(), $main_fallback );
check( true === $document['robots']['noindex'], 'a fallback overview variant must be noindex' );
check( $bare_url === $document['canonical'], 'a fallback overview variant must keep the bare canonical' );
check(
	$bare_url === ( $document['alternates']['en'] ?? null )
	&& home_url( '/pl/network/courses/test-course/' ) === ( $document['alternates']['pl'] ?? null )
	&& ! isset( $document['alternates']['fr'] ),
	'a fallback overview variant must keep the existing versions as alternates and invent none'
);

// The source language itself stays indexable.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=en';
$_GET = array( 'lang' => 'en' );
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( false === $document['robots']['noindex'], 'a source-language ?lang must stay indexable' );
check( 'Course 41' === $document['title'], 'a query variant must still set its title' );

// Sub-routes are noindex and have no alternates.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/content/session-one/';
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( true === $document['robots']['noindex'], 'a course sub-route must stay noindex' );
check( ! isset( $document['alternates'] ), 'a course sub-route must print no alternates' );
check( 'Course 41' === $document['title'] && 'Course 41 – IARF' === $document['document_title'], 'a course sub-route must still set its title' );

// A sub-route with a non-source ?lang must not gain alternates either.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/content/session-one/?lang=pl';
$_GET = array( 'lang' => 'pl' );
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( true === $document['robots']['noindex'], 'a course sub-route with a non-source ?lang must stay noindex' );
check( ! isset( $document['alternates'] ), 'a course sub-route with a non-source ?lang must print no alternates' );

// A document that was already noindexed never gains alternates on a variant.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl';
$_GET = array( 'lang' => 'pl' );
$document = iarf_lms_build_course_seo_document(
	array_merge( base_document(), array( 'robots' => array( 'noindex' => true, 'nofollow' => false ) ) ),
	$main
);
check( true === $document['robots']['noindex'], 'an already noindexed overview variant must stay noindex' );
check( ! isset( $document['alternates'] ), 'an already noindexed overview variant must print no alternates' );

// Prefixed overview.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
iarf_network_set_content_language( 'pl' );
$prefixed_course = clone $main;
$prefixed_course->title = 'Kurs testowy';
$prefixed_course->description = 'Opis kursu';
$document = iarf_lms_build_course_seo_document( base_document(), $prefixed_course );
check( home_url( '/pl/network/courses/test-course/' ) === $document['canonical'], 'the prefixed canonical must be the equivalent' );
check( false === $document['robots']['noindex'], 'the prefixed overview must be indexable' );
check( 'pl_PL' === $document['og_locale'], 'the prefixed Open Graph locale must be the page language' );
check( in_array( 'en_GB', (array) $document['og_locale_alternates'], true ), 'the source Open Graph locale must be an alternate' );
check( 'pl' === schema_node( $document, 'Course' )['inLanguage'], 'the Course inLanguage must be the page language' );
check( '2026-01-01T11:00:00+01:00' === $document['published'] && '2026-02-01T11:00:00+01:00' === $document['modified'], 'the document must give the moments of creation and change, which the course row keeps in UTC' );
check( 'pl' === schema_node( $document, 'WebPage' )['inLanguage'], 'the WebPage inLanguage must be the page language' );
check( $document['canonical'] . '#course' === schema_node( $document, 'Course' )['@id'], 'the Course @id must use the prefixed canonical' );
check( $document['canonical'] . '#webpage' === schema_node( $document, 'WebPage' )['@id'], 'the WebPage @id must use the prefixed canonical' );
check( 'Kurs testowy' === $document['title'], 'the prefixed branch must use the localized title' );

// A 404 that looks like a course URL keeps the theme 404 document.
reset_request();
$GLOBALS['iarf_test_is_404'] = true;
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_course_seo_document(
	array_merge( base_document(), array( 'robots' => array( 'noindex' => true ) ) ),
	$main
);
check( true === $document['robots']['noindex'], 'a 404 must stay noindex' );
check( '' === $document['canonical'], 'a 404 must not print a course canonical' );
check( ! isset( $document['alternates'] ), 'a 404 must not print alternates' );

// Prefixed without an equivalent: served for readers, with the bare page as its canonical.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
iarf_network_set_content_language( 'de' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array( translated_row( 'en' ) );
$GLOBALS['iarf_test_enrich'][41]['fallback'] = true;
$GLOBALS['iarf_test_is_404'] = false;
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( true === $document['robots']['noindex'], 'a prefixed URL without an equivalent must be noindex' );
check( home_url( '/network/courses/test-course/' ) === $document['canonical'], 'a prefixed URL without an equivalent must name the bare page' );
check( ! isset( $document['alternates'] ), 'a prefixed URL without an equivalent must not print alternates' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);
$GLOBALS['iarf_test_enrich'][41]['fallback'] = false;
$GLOBALS['iarf_test_is_404'] = false;

// A content language alone never makes a sub-route prefixed.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/content/session-one/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( $bare_url === $document['canonical'], 'a sub-route must keep the bare canonical' );
check( true === $document['robots']['noindex'], 'a sub-route must stay noindex' );
check( ! isset( $document['alternates'] ), 'a sub-route must print no alternates' );

/* ------------------------------------------- what social sites show for a course */

$social = static function ( string $uri, array $sessions, array $course = array() ) use ( $main ): array {
	reset_request();
	$_SERVER['REQUEST_URI'] = $uri;
	$item                   = (object) array_merge(
		(array) $main,
		array(
			'image_url'    => 'https://iarf.test/cover?hash=c',
			'image_width'  => 1600,
			'image_height' => 900,
			'syllabus'     => $sessions,
		),
		$course
	);
	return iarf_lms_build_course_seo_document( base_document(), $item );
};
$session_at = static function ( int $id, string $starts, string $picture = '', array $slots = array(), int $parent = 0 ): object {
	return (object) array(
		'id'               => $id,
		'parent_id'        => $parent,
		'slug'             => "session-{$id}",
		'title'            => "Session {$id}",
		'start_date'       => gmdate( 'Y-m-d H:i:s', strtotime( $starts ) ),
		'duration_minutes' => 60,
		'image_url'        => $picture,
		'image_width'      => 1200,
		'image_height'     => 800,
		'occurrences'      => $slots,
	);
};
$overview = '/network/courses/test-course/';
$cover    = 'https://iarf.test/cover?hash=c';
$held     = $session_at( 1, '-3 days', 'https://iarf.test/one?hash=1' );
$next     = $session_at( 2, '+1 day', 'https://iarf.test/two?hash=2' );
$after    = $session_at( 3, '+8 days', 'https://iarf.test/three?hash=3' );

$document = $social( $overview, array( $held, $next, $after ), array( 'cover_mode' => 'fixed' ) );
check( 'https://iarf.test/two?hash=2' === $document['image']['url'], 'a course must be shared with the picture of its next session' );
check( array( 1200, 800 ) === array( $document['image']['width'], $document['image']['height'] ), 'the picture must come with its size' );
check( $main->title === $document['title'], 'the next session must lend its picture only, not its title' );
check( $cover === schema_node( $document, 'Course' )['image'], 'the course itself must keep its cover for search engines' );

$on_now = $session_at( 4, '-10 minutes', 'https://iarf.test/four?hash=4' );
check( 'https://iarf.test/four?hash=4' === $social( $overview, array( $on_now, $next ) )['image']['url'], 'the session on now comes before the next one' );
$plain = $social( $overview, array( $held ) );
check( $cover === $plain['image']['url'] && 1600 === $plain['image']['width'], 'with nothing ahead the course cover must stand, with its size' );
check( $cover === $social( $overview, array( $session_at( 5, '+1 day' ), $after ) )['image']['url'], 'a next session without a picture must not borrow the one after it' );
$signed = $session_at( 6, '+1 day', 'https://iarf.test/six?viewer=0&expires=1&signature=x' );
check( $cover === $social( $overview, array( $signed ) )['image']['url'], 'an address that expires must not be given to social sites' );

$document = $social( "{$overview}content/session-1/", array( $held, $next ) );
check( 'https://iarf.test/one?hash=1' === $document['image']['url'], "a session's page must have that session's picture" );
check( 'Session 1 – ' . $main->title === $document['title'], "a session's page must be named after it" );
check( str_ends_with( $document['canonical'], '/courses/test-course/content/session-1/' ), "a session's page must have its own address" );
check( true === $document['robots']['noindex'], "a session's page must stay out of search results" );
$bare_session = $session_at( 7, '-9 days' );
check( $cover === $social( "{$overview}content/session-7/", array( $bare_session, $next ) )['image']['url'], 'a session without a picture must have the cover, never another session\'s' );
$held_twice = $session_at( 8, '+2 days', 'https://iarf.test/eight?hash=8', array( $session_at( 9, '+2 days', '', array(), 8 ) ) );
check( 'https://iarf.test/eight?hash=8' === $social( "{$overview}content/session-9/", array( $held_twice ) )['image']['url'], "a time slot must have its session's picture" );
check( 'https://iarf.test/eight?hash=8' === $social( $overview, array( $held_twice ) )['image']['url'], "a course whose next session has time slots must have that session's picture" );
check( $main->title === $social( "{$overview}content/no-such-session/", array( $next ) )['title'], 'an unknown session must leave the page as the course\'s' );

/* ---------------------------------------------------------------- 6. neutral parity */

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
iarf_network_set_content_language( 'pl' );
$theme_base = base_document();
$theme_base['schema'] = array(
	array( '@type' => 'Organization', '@id' => 'https://iarf.test/#organization', 'name' => 'IARF', 'url' => 'https://iarf.test/' ),
	array( '@type' => 'WebSite', '@id' => 'https://iarf.test/#website', 'url' => 'https://iarf.test/', 'name' => 'IARF' ),
	array( '@type' => 'ImageObject', '@id' => 'https://iarf.test/#primaryimage', 'url' => 'https://iarf.test/image.jpg' ),
	array( '@type' => 'WebPage', '@id' => 'https://iarf.test/old/#webpage', 'url' => 'https://iarf.test/old/' ),
	array( '@type' => 'BreadcrumbList', '@id' => 'https://iarf.test/old/#breadcrumb', 'itemListElement' => array() ),
);
$neutral = iarf_lms_build_course_seo_document( iarf_lms_neutral_seo_document(), $prefixed_course );
$theme   = iarf_lms_build_course_seo_document( $theme_base, $prefixed_course );
foreach ( array( 'canonical', 'robots', 'alternates', 'og_locale', 'og_locale_alternates', 'title', 'document_title', 'description' ) as $field ) {
	check( ( $theme[ $field ] ?? null ) === ( $neutral[ $field ] ?? null ), 'neutral and theme document disagree on ' . $field );
}
foreach ( array( 'Course', 'WebPage', 'BreadcrumbList' ) as $type ) {
	check( schema_node( $theme, $type ) === schema_node( $neutral, $type ), 'neutral and theme document disagree on the ' . $type . ' node' );
}
check( 1 === count( array_keys( $neutral['alternates'], $neutral['canonical'], true ) ), 'the document must print exactly one canonical alternate for the page language' );

/* ---------------------------------------------------------------- 6a. the course's own picture is its primary image */

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/';
$site_card_base = base_document();
$site_card_base['schema'] = array(
	array( '@type' => 'ImageObject', '@id' => 'https://iarf.test/#primaryimage', 'url' => 'https://iarf.test/social-card.jpg' ),
);
$cover_course = (object) array_merge(
	(array) $main,
	array( 'image_url' => 'https://iarf.test/cover?hash=c', 'image_width' => 1600, 'image_height' => 900, 'syllabus' => array() )
);
$cover_document = iarf_lms_build_course_seo_document( $site_card_base, $cover_course );
$primary_images = array_values(
	array_filter( $cover_document['schema'], static fn( $node ) => str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) )
);
check( 1 === count( $primary_images ) && 'https://iarf.test/cover?hash=c' === $primary_images[0]['url'], 'the course page must name its own cover as its primary image, not the site card' );
check( ( schema_node( $cover_document, 'WebPage' )['primaryImageOfPage']['@id'] ?? null ) === $primary_images[0]['@id'], 'the course page must point its WebPage at its own primary image' );

/* ---------------------------------------------------------------- 6b. catalogue and learner sub-route documents */

$catalogue_alternates = array(
	'en'        => home_url( '/network/courses/' ),
	'de'        => home_url( '/de/network/courses/' ),
	'pl'        => home_url( '/pl/network/courses/' ),
	'x-default' => home_url( '/network/courses/' ),
);

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/';
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( home_url( '/network/courses/' ) === $document['canonical'], 'the bare catalogue canonical must be itself' );
check( false === $document['robots']['noindex'], 'the bare catalogue must be indexable' );
check( $catalogue_alternates === $document['alternates'], 'the bare catalogue must list every launched catalogue' );
check( ! isset( $document['og_locale'] ), 'the bare catalogue must keep the base Open Graph locale' );

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( home_url( '/pl/network/courses/' ) === $document['canonical'], 'the prefixed catalogue canonical must be itself' );
check( false === $document['robots']['noindex'], 'the prefixed catalogue must be indexable' );
check( $catalogue_alternates === $document['alternates'], 'the prefixed catalogue must carry the same alternates' );
check( 'pl_PL' === $document['og_locale'], 'the prefixed catalogue Open Graph locale must be its language' );
check( array( 'en_GB', 'de_DE' ) === $document['og_locale_alternates'], 'the prefixed catalogue must list the other catalogue locales' );
check( home_url( '/pl/network/courses/' ) . '#webpage' === schema_node( $document, 'CollectionPage' )['@id'], 'the CollectionPage must use the prefixed canonical' );
$catalogue_links = array_column( (array) schema_node( $document, 'ItemList' )['itemListElement'], 'url' );
check( in_array( home_url( '/pl/network/courses/test-course/' ), $catalogue_links, true ), 'a prefixed catalogue must link a course equivalent' );
check( in_array( home_url( '/network/courses/polish-course/' ), $catalogue_links, true ), 'a course without the equivalent must keep its bare link' );

// A filtered catalogue is noindex but keeps the alternates the control needs.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/?type=webinar';
$_GET = array( 'type' => 'webinar' );
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( true === $document['robots']['noindex'], 'a filtered prefixed catalogue must be noindex' );
check( $catalogue_alternates === $document['alternates'], 'a filtered prefixed catalogue must keep its alternates' );

// The prefixed catalogue's course links and JSON-LD come from the same cached decision.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/';
iarf_network_set_content_language( 'pl' );
iarf_lms_build_catalogue_seo_document( base_document() );
check( 1 === ( $GLOBALS['iarf_test_object_cache'][ iarf_network_course_equivalent_cache_group() ]['41:1:pl'] ?? null ), 'the catalogue document must use the cached per-course decision' );
check( 0 === $GLOBALS['iarf_test_course_reads'], 'the catalogue document must not build a projection per course' );

// A language whose catalogue lists no translated course is not an equivalent.
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
);
$equivalent_catalogues = array(
	'en'        => home_url( '/network/courses/' ),
	'pl'        => home_url( '/pl/network/courses/' ),
	'x-default' => home_url( '/network/courses/' ),
);
reset_request();
check( array( 'pl' ) === iarf_lms_catalogue_equivalent_languages(), 'only languages with a translated course must count' );
$_SERVER['REQUEST_URI'] = '/network/courses/';
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( $equivalent_catalogues === $document['alternates'], 'the bare catalogue must leave out a language without a translated course' );
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( false === $document['robots']['noindex'] && $equivalent_catalogues === $document['alternates'], 'a catalogue with courses must stay indexable with the equivalent catalogues' );
check( array( 'en_GB' ) === $document['og_locale_alternates'], 'an empty catalogue must not be an Open Graph alternate' );
reset_request();
$_SERVER['REQUEST_URI'] = '/de/network/courses/';
check( array( 'iarf_network_app' => '1' ) === prefixed_request( '/de/network/courses/' ), 'an empty prefixed catalogue must still be served' );
iarf_network_set_content_language( 'de' );
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( true === $document['robots']['noindex'] && false === $document['robots']['nofollow'], 'an empty prefixed catalogue must be noindex,follow' );
check( home_url( '/de/network/courses/' ) === $document['canonical'], 'an empty prefixed catalogue must keep its own canonical' );
check( array( 'en' => home_url( '/network/courses/' ), 'de' => home_url( '/de/network/courses/' ), 'pl' => home_url( '/pl/network/courses/' ), 'x-default' => home_url( '/network/courses/' ) ) === $document['alternates'], 'an empty prefixed catalogue must keep its own entry for the language control' );
reset_request();
$locs = array_column( ( new IARF_LMS_Sitemap_Provider() )->get_url_list( 1 ), 'loc' );
check( array( home_url( '/network/courses/' ), home_url( '/pl/network/courses/' ) ) === array_slice( $locs, 0, 2 ) && ! in_array( home_url( '/de/network/courses/' ), $locs, true ), 'the sitemap must leave out an empty catalogue' );
// The theme's language control reaches every served catalogue, empty ones included.
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/';
check(
	array( 'en' => home_url( '/network/courses/' ), 'de' => home_url( '/de/network/courses/' ), 'pl' => home_url( '/pl/network/courses/' ) ) === iarf_lms_catalogue_language_links( array() ),
	'the catalogue must link every launched catalogue for the language control'
);
check( array( 'de' => 'kept' ) === array_intersect_key( iarf_lms_catalogue_language_links( array( 'de' => 'kept' ) ), array( 'de' => true ) ), 'a link another product set must win' );
reset_request();
$_SERVER['REQUEST_URI'] = '/network/members/';
check( array() === iarf_lms_catalogue_language_links( array() ), 'only the catalogue links its languages' );
$GLOBALS['iarf_test_enrich'][41]['rows'] = array(
	array( 'language' => 'en', 'source' => true, 'has_translated_session' => true ),
	translated_row( 'pl' ),
	translated_row( 'de' ),
);

// Without public reads for the site no catalogue has a language version.
reset_request();
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$_SERVER['REQUEST_URI'] = '/network/courses/';
$document = iarf_lms_build_catalogue_seo_document( base_document() );
check( ! isset( $document['alternates'] ), 'no catalogue alternates without public reads for the site' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';

// A prefixed learner sub-route: noindex, its own canonical, the same page in
// every language the course has.
$session_alternates = array(
	'en'        => home_url( '/network/courses/test-course/content/session-one/' ),
	'de'        => home_url( '/de/network/courses/test-course/content/session-one/' ),
	'pl'        => home_url( '/pl/network/courses/test-course/content/session-one/' ),
	'x-default' => home_url( '/network/courses/test-course/content/session-one/' ),
);
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/content/session-one/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_course_seo_document( base_document(), $prefixed_course );
check( home_url( '/pl/network/courses/test-course/content/session-one/' ) === $document['canonical'], 'a prefixed sub-route canonical must be the page itself' );
check( true === $document['robots']['noindex'], 'a prefixed sub-route must be noindex' );
check( false === $document['robots']['nofollow'], 'a prefixed sub-route must stay followable' );
check( $session_alternates === ( $document['alternates'] ?? null ), 'a prefixed sub-route must list the same page in each language' );
check( 'pl_PL' === $document['og_locale'], 'a prefixed sub-route Open Graph locale must be its language' );
check( 'Kurs testowy' === $document['title'], 'a prefixed sub-route must use the localized title' );
check( home_url( '/pl/network/courses/test-course/' ) . '#course' === schema_node( $document, 'Course' )['@id'], 'the Course entity must stay the prefixed overview' );
check( $document['canonical'] . '#webpage' === schema_node( $document, 'WebPage' )['@id'], 'the WebPage must be the sub-route itself' );
check( home_url( '/pl/network/courses/' ) === schema_node( $document, 'BreadcrumbList' )['itemListElement'][1]['item'], 'a prefixed page must link the prefixed catalogue in its breadcrumb' );

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/discussion';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_course_seo_document( base_document(), $prefixed_course );
check( home_url( '/pl/network/courses/test-course/discussion/' ) === $document['canonical'], 'a prefixed tab canonical must be slash-terminated' );
check( home_url( '/de/network/courses/test-course/discussion/' ) === ( $document['alternates']['de'] ?? null ), 'a prefixed tab must offer the same tab in another language' );

// An already noindexed base document gains no alternates on a sub-route.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/content/session-one/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_course_seo_document( array_merge( base_document(), array( 'robots' => array( 'noindex' => true, 'nofollow' => false ) ) ), $prefixed_course );
check( ! isset( $document['alternates'] ), 'an already noindexed prefixed sub-route must print no alternates' );

// The prefixed overview breadcrumb names the prefixed catalogue; the bare one the bare catalogue.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
iarf_network_set_content_language( 'pl' );
$document = iarf_lms_build_course_seo_document( base_document(), $prefixed_course );
check( home_url( '/pl/network/courses/' ) === schema_node( $document, 'BreadcrumbList' )['itemListElement'][1]['item'], 'a prefixed overview breadcrumb must link the prefixed catalogue' );
check( home_url( '/pl/network/courses/test-course/' ) . '#course' === schema_node( $document, 'Course' )['@id'], 'the prefixed overview Course @id must not change' );
reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/';
$document = iarf_lms_build_course_seo_document( base_document(), $main );
check( home_url( '/network/courses/' ) === schema_node( $document, 'BreadcrumbList' )['itemListElement'][1]['item'], 'a bare overview breadcrumb must link the bare catalogue' );

/* ---------------------------------------------------------------- 7. sitemap */

reset_request();
$provider = new IARF_LMS_Sitemap_Provider();
$subtypes = $provider->get_object_subtypes();
check( array_key_exists( 'course-translations', $subtypes ), 'a non-empty launch set must list the translation subtype' );
check( array_key_exists( '', $subtypes ), 'the ordinary course sitemap must remain listed' );
$urls = $provider->get_url_list( 1, 'course-translations' );
$locs = array_column( $urls, 'loc' );
check( in_array( home_url( '/pl/network/courses/test-course/' ), $locs, true ), 'the translation sitemap must list each existing equivalent' );
check( 1 === $provider->get_max_num_pages( 'course-translations' ), 'one page of translation URLs is expected' );
$locs = array_column( $provider->get_url_list( 1 ), 'loc' );
check(
	array( home_url( '/network/courses/' ), home_url( '/de/network/courses/' ), home_url( '/pl/network/courses/' ) ) === array_slice( $locs, 0, 3 ),
	'the course sitemap must list the bare catalogue, then each launched catalogue'
);
check( in_array( home_url( '/network/courses/test-course/' ), $locs, true ), 'the course sitemap must still list bare courses' );
check( 1 === $provider->get_max_num_pages(), 'one page of course URLs is expected' );
// The course row's times are UTC: 10:00 there is 11:00 on the site's clock.
foreach ( array( '' => home_url( '/network/courses/' ), 'course-translations' => home_url( '/pl/network/courses/test-course/' ) ) as $subtype => $loc ) {
	$dated = array_column( $provider->get_url_list( 1, $subtype ), 'lastmod', 'loc' );
	check( '2026-02-01T11:00:00+01:00' === ( $dated[ $loc ] ?? '' ), 'the sitemap must give the moment of the last change, not ' . ( $dated[ $loc ] ?? 'nothing' ) . ', for ' . $loc );
}
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
reset_request();
$locs = array_column( $provider->get_url_list( 1 ), 'loc' );
check( ! in_array( home_url( '/pl/network/courses/' ), $locs, true ), 'no prefixed catalogue in the sitemap without public reads for the site' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';

reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array();
$provider = new IARF_LMS_Sitemap_Provider();
check( ! array_key_exists( 'course-translations', $provider->get_object_subtypes() ), 'an empty launch set must not list the subtype' );
check( array() === $provider->get_url_list( 1, 'course-translations' ), 'an empty launch set must produce no translation URLs' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );

/* ---------------------------------------------------------------- 8. integration filters */

reset_request();
check(
	home_url( '/pl/network/courses/test-course/' ) === iarf_network_filter_app_equivalent_url( null, $bare_url, 'pl' ),
	'the adapter filter must map a bare overview URL to the equivalent'
);
check(
	home_url( '/pl/network/courses/test-course/' ) . '#overview' === iarf_network_filter_app_equivalent_url( null, $bare_url . '#overview', 'pl-PL' ),
	'the adapter filter must keep the fragment and normalise the language'
);
check(
	'keep' === iarf_network_filter_app_equivalent_url( 'keep', 'https://elsewhere.test/network/courses/test-course/', 'pl' ),
	'the adapter filter must ignore another host'
);
check(
	'keep' === iarf_network_filter_app_equivalent_url( 'keep', home_url( '/network/courses/no-such-course/' ), 'pl' ),
	'the adapter filter must ignore unknown courses'
);
check(
	'keep' === iarf_network_filter_app_equivalent_url( 'keep', home_url( '/network/courses/test-course/' ), 'fr' ),
	'the adapter filter must ignore languages outside the launch set'
);

// Route roots.
reset_request();
$roots = iarf_network_filter_app_route_roots( array() );
$paths = array_column( $roots, 'path' );
check( in_array( 'network', $paths, true ) && in_array( 'register', $paths, true ), 'the Network and register roots must be declared' );
check( 2 === count( $roots ), 'no calendar page means exactly two roots' );
$GLOBALS['iarf_test_options']['iarf_cal_default_page'] = 77;
$GLOBALS['iarf_test_pages'][77] = (object) array( 'ID' => 77, 'post_type' => 'page', 'post_status' => 'publish', 'uri' => 'network/calendar' );
$roots = iarf_network_filter_app_route_roots( array() );
check( 3 === count( $roots ), 'a published calendar page must be declared' );
check( 'network/calendar' === $roots[2]['path'] && 77 === $roots[2]['page_id'], 'the calendar root must carry its page URI and id' );
$GLOBALS['iarf_test_pages'][77]->post_status = 'draft';
check( 2 === count( iarf_network_filter_app_route_roots( array() ) ), 'a draft calendar page must not be declared' );
unset( $GLOBALS['iarf_test_options']['iarf_cal_default_page'] );

// Language attributes and adapter language.
reset_request();
check( 'xx' === iarf_network_filter_content_language( 'xx' ), 'the adapter language must pass through on bare requests' );
check( 'lang="en-US" dir="ltr"' === iarf_network_filter_language_attributes( 'lang="en-US" dir="ltr"' ), 'bare requests keep the normal language attributes' );
iarf_network_set_content_language( 'pl' );
check( 'pl' === iarf_network_filter_content_language( 'xx' ), 'the adapter must receive the prefix language' );
check( 'lang="pl-PL" dir="ltr"' === iarf_network_filter_language_attributes( 'lang="en-US" dir="ltr"' ), 'the prefix language must set html lang' );
check( '/network/courses/test-course/' === iarf_network_bare_request_path( '/pl/network/courses/test-course/' ), 'the prefix must be removable from the request path' );

// A bare overview reports the language its read resolved, once the prefixed
// request has been settled at template_redirect.
$main_pl = clone $main;
$main_pl->resolved_language = 'pl';
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl';
check( 'pl' === iarf_network_bare_overview_language( $main_pl ), 'a bare overview must report the language its read resolved' );
$main_source = clone $main;
unset( $main_source->resolved_language );
check( iarf_network_normalize_language( $main->source_language ) === iarf_network_bare_overview_language( $main_source ), 'a bare overview without a resolution must report its source' );
check( '' === iarf_network_bare_overview_language( null ), 'no course must report no language' );
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/content/session-one/?lang=pl';
check( '' === iarf_network_bare_overview_language( $main_pl ), 'a course sub-route must report no language' );

reset_request();
$_SERVER['REQUEST_URI'] = '/network/courses/test-course/?lang=pl';
$_GET = array( 'lang' => 'pl' );
check( 'xx' === iarf_network_filter_content_language( 'xx' ), 'before template_redirect the adapter language must pass through' );
$GLOBALS['iarf_test_did_actions']['template_redirect'] = 1;
$GLOBALS['iarf_test_doing_action']                     = 'template_redirect';
check( 'xx' === iarf_network_filter_content_language( 'xx' ), 'during template_redirect the adapter language must pass through' );
$GLOBALS['iarf_test_doing_action'] = '';
// The request's public course read is cached (from an earlier case), so compare
// with whatever that read resolved.
$cached_read = iarf_get_current_public_course_for_seo();
check(
	is_object( $cached_read ) && '' !== (string) ( $cached_read->resolved_language ?? '' )
	&& iarf_network_normalize_language( $cached_read->resolved_language ) === iarf_network_filter_content_language( 'xx' ),
	'after template_redirect a bare overview must report its resolved language'
);
$_SERVER['REQUEST_URI'] = '/network/courses/';
check( 'xx' === iarf_network_filter_content_language( 'xx' ), 'a non-overview request must pass the adapter language through' );
unset( $GLOBALS['iarf_test_did_actions']['template_redirect'] );

/* ---------------------------------------------------------------- 9. rewrite route */

reset_request();
$GLOBALS['iarf_test_rewrite_rules'] = array();
iarf_network_register_rewrite_rules();
$patterns = array_column( $GLOBALS['iarf_test_rewrite_rules'], 0 );
check( in_array( '^(de|hi|hu|ja|nl|pl)/network/courses/([^/]+)/?$', $patterns, true ), 'the prefixed overview route must be registered' );
check(
	array( iarf_network_prefixed_catalogue_rule(), iarf_network_prefixed_course_rule(), iarf_network_prefixed_course_subroute_rule(), iarf_network_prefixed_register_rule(), iarf_network_prefixed_onboarding_rule() )
		=== array_values( array_intersect( $patterns, iarf_network_prefixed_lms_rules() ) ),
	'the prefixed catalogue, overview, sub-route, registration and sign-up rules must be registered in that order'
);
foreach ( $GLOBALS['iarf_test_rewrite_rules'] as $rule ) {
	if ( iarf_network_prefixed_catalogue_rule() === $rule[0] ) {
		check( 'index.php?iarf_network_app=1&iarf_network_content_language=$matches[1]' === $rule[1] && 'top' === $rule[2], 'the prefixed catalogue rule must carry the language' );
	}
	if ( iarf_network_prefixed_course_subroute_rule() === $rule[0] ) {
		check( str_contains( $rule[1], 'iarf_network_course_slug=$matches[2]' ) && 'top' === $rule[2], 'the prefixed sub-route rule must carry the language and slug' );
	}
}
$prefixed_rule = null;
foreach ( $GLOBALS['iarf_test_rewrite_rules'] as $rule ) {
	if ( '^(de|hi|hu|ja|nl|pl)/network/courses/([^/]+)/?$' === $rule[0] ) {
		$prefixed_rule = $rule;
	}
}
check( null !== $prefixed_rule, 'the prefixed overview rule must be found' );
check(
	str_contains( $prefixed_rule[1], 'iarf_network_content_language=$matches[1]' )
	&& str_contains( $prefixed_rule[1], 'iarf_network_course_slug=$matches[2]' ),
	'the prefixed route must carry the language and slug query vars'
);

// One flush after a rules version change, never again for the same version.
$GLOBALS['iarf_test_rewrite_flushes'] = 0;
$GLOBALS['iarf_test_options']['iarf_network_rewrite_rules_version'] = '2';
iarf_network_maybe_flush_rewrite_rules();
check( 1 === $GLOBALS['iarf_test_rewrite_flushes'], 'an outdated rules version must flush once' );
check( iarf_network_rewrite_rules_signature() === $GLOBALS['iarf_test_options']['iarf_network_rewrite_rules_version'], 'the current rules signature must be stored' );
check( '6' === IARF_NETWORK_REWRITE_RULES_VERSION, 'the whole-segment bare rules must bump the rules version' );
iarf_network_maybe_flush_rewrite_rules();
check( 1 === $GLOBALS['iarf_test_rewrite_flushes'], 'the rules must not flush again for the same version' );

// Every other prefixed Network address has a catch-all, tried after the LMS
// and calendar rules. The calendar's own pattern comes from its code.
check( '^(de|hi|hu|ja|nl|pl)/network(?:/(.*))?$' === iarf_network_prefixed_network_rule(), 'the catch-all must use the prefix table' );
$calendar_script = 'define("ABSPATH", __DIR__);'
	. 'class IARF_Cal_Event_Translation_Source {}'
	. 'function add_action() {} function add_filter() {}'
	. 'function apply_filters( $tag, $value ) { return "iarf_network_prefix_languages" === $tag ? array("de", "hi", "hu", "ja", "nl", "pl") : $value; } function get_option( $name, $default = false ) { return $default; } function get_locale() { return "en_US"; }'
	. 'require ' . var_export( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-equivalents.php', true ) . ';'
	. 'echo json_encode( array( iarf_cal_prefixed_event_rule( "calendar", "event" ), iarf_cal_prefixed_event_rule( "network/calendar", "event" ) ) );';
$calendar_output = array();
exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $calendar_script ) . ' 2>&1', $calendar_output, $calendar_status );
$calendar_rules = json_decode( implode( '', $calendar_output ), true );
check( 0 === $calendar_status && is_array( $calendar_rules ) && 2 === count( $calendar_rules ), 'the calendar prefixed event rule must load: ' . implode( ' ', $calendar_output ) );

/** The rule WordPress would match first, trying registered top rules in order. */
function first_matching_rule( string $uri ): ?string {
	$path = trim( (string) parse_url( $uri, PHP_URL_PATH ), '/' );
	$top  = array_values( array_filter( $GLOBALS['iarf_test_rewrite_rules'], static fn ( $rule ) => 'top' === $rule[2] ) );
	foreach ( $top as $rule ) {
		if ( 1 === preg_match( '#^' . $rule[0] . '#', $path ) ) {
			return $rule[0];
		}
	}
	return null;
}

$GLOBALS['iarf_test_rewrite_rules'] = array();
iarf_network_register_rewrite_rules(); // init, priority 10
foreach ( $calendar_rules as $calendar_rule ) {
	add_rewrite_rule( $calendar_rule, 'index.php?page_id=7&iarf_cal_event=$matches[2]', 'top' ); // init, priority 10
}
iarf_network_register_prefixed_network_rule(); // init, priority 15
$catch_all = iarf_network_prefixed_network_rule();
check( array( $catch_all, 'index.php?iarf_network_content_language=$matches[1]', 'top' ) === end( $GLOBALS['iarf_test_rewrite_rules'] ), 'the catch-all must be the last top rule' );
foreach ( array( '/pl/network/members/x', '/pl/network/groups/y/', '/pl/network/activity', '/pl/network/', '/de/network/messages/3/' ) as $uri ) {
	check( $catch_all === first_matching_rule( $uri ), 'an unserved prefixed Network address must reach the catch-all: ' . $uri );
}
foreach ( array(
	'/pl/network/courses/'                       => iarf_network_prefixed_catalogue_rule(),
	'/pl/network/courses/test-course/'           => iarf_network_prefixed_course_rule(),
	'/pl/network/courses/test-course/content/s/' => iarf_network_prefixed_course_subroute_rule(),
	'/pl/network/courses/test-course/work/'      => iarf_network_prefixed_course_subroute_rule(),
	'/pl/register/'                              => iarf_network_prefixed_register_rule(),
	'/pl/register'                               => iarf_network_prefixed_register_rule(),
	'/pl/network/google-onboarding/'             => iarf_network_prefixed_onboarding_rule(),
	'/pl/network/google-onboarding'              => iarf_network_prefixed_onboarding_rule(),
	'/pl/calendar/event/open-day/'               => $calendar_rules[0],
	'/pl/network/calendar/event/open-day/'       => $calendar_rules[1],
	'/network/members/x'                         => '^network(?:/(.*))?$',
	'/network'                                   => '^network(?:/(.*))?$',
	'/register/'                                 => '^register(?:/(.*))?$',
	'/register/x'                                => '^register(?:/(.*))?$',
) as $uri => $expected ) {
	check( $expected === first_matching_rule( $uri ), 'this address must keep its own rule, not the catch-all: ' . $uri );
}
foreach ( array( '/network-guide/', '/networking', '/pl/network-guide/', '/register-now-for-the-congress/', '/registered-charities/' ) as $uri ) {
	check( null === first_matching_rule( $uri ), 'a page whose slug starts with a route name must reach the page rules: ' . $uri );
}
check( function_exists( 'iarf_network_register_prefixed_network_rule' ) && str_contains( $bootstrap, "add_action('init', 'iarf_network_register_prefixed_network_rule', 15);" ), 'the catch-all must register after the Network and calendar rules and before the flush' );
check( str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/rewrites.php' ), "IARF_Events_Module::activate();\n    }\n    iarf_network_register_prefixed_network_rule();\n    flush_rewrite_rules( false );" ), 'activation must register the catch-all after the calendar rules' );

/** Run one request matched by the catch-all through the request filter and the handler. */
function catch_all_request( string $uri, array $get = array() ): array {
	reset_request();
	$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_network_rule() );
	$_SERVER['REQUEST_URI'] = $uri;
	$_GET                   = $get;
	$vars = (array) apply_filters( 'request', array( 'iarf_network_content_language' => 'pl' ) );
	try {
		iarf_network_handle_prefixed_course_request();
	} catch ( Iarf_Test_Redirect $redirect ) {
		return array( $vars, $redirect );
	}
	return array( $vars, null );
}

foreach ( array(
	array( '/pl/network/members/x', array(), '/network/members/x' ),
	array( '/pl/network/groups/y/', array(), '/network/groups/y/' ),
	array( '/pl/network/activity?tag=z', array( 'tag' => 'z' ), '/network/activity?tag=z' ),
	array( '/pl/network/activity?tag=z&lang=de', array( 'tag' => 'z', 'lang' => 'de' ), '/network/activity?tag=z' ),
	array( '/pl/network/', array(), '/network/' ),
	array( '/de/network/members/%e6%97%a5/', array(), '/network/members/%e6%97%a5/' ),
) as list( $uri, $get, $bare ) ) {
	list( $vars, $redirect ) = catch_all_request( $uri, $get );
	check( ! array_key_exists( 'error', $vars ), 'an unserved prefixed Network address must not be a 404: ' . $uri );
	check( null !== $redirect && 302 === $redirect->status, 'an unserved prefixed Network address must redirect temporarily: ' . $uri );
	check( null !== $redirect && home_url( $bare ) === $redirect->location, 'the redirect must name the bare path and query without lang: ' . $uri );
	check( null === iarf_network_content_language(), 'the catch-all must not publish a language: ' . $uri );
}
list( $vars, $redirect ) = catch_all_request( '/hu/network/members/x' );
check( array( 'error' => '404' ) === $vars && null === $redirect, 'an unlaunched prefix must stay a 404' );
list( $vars, $redirect ) = catch_all_request( '/p%6C/network/members/x' );
check( array( 'error' => '404' ) === $vars && null === $redirect, 'an encoded prefix reaching the catch-all must be a 404' );
// Query vars never steer it: only the matched rule and the raw path do.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/calendar/event/open-day/';
$GLOBALS['wp'] = (object) array( 'matched_rule' => $calendar_rules[0] );
check( null === iarf_network_prefixed_network_fallback(), 'a request matched by another rule must not be handled by the catch-all' );

/* ---------------------------------------------------------------- 9b. guest registration and sign-up pages */

check( '^(de|hi|hu|ja|nl|pl)/register/?$' === iarf_network_prefixed_register_rule(), 'the registration rule must use the prefix table and end at the path' );
check( '^(de|hi|hu|ja|nl|pl)/network/google-onboarding/?$' === iarf_network_prefixed_onboarding_rule(), 'the sign-up rule must use the prefix table and end at the path' );
foreach ( array( '/pl/register/x', '/pl/register/x/y', '/xx/register/' ) as $uri ) {
	check( null === first_matching_rule( $uri ), 'a path below registration, or an unknown prefix, must reach no Network rule: ' . $uri );
}
check( $catch_all === first_matching_rule( '/pl/network/google-onboarding/x' ), 'a path below the sign-up page must still reach the catch-all' );
check( iarf_network_prefixed_register_rule() !== first_matching_rule( '/register/' ), 'the bare registration route must keep its own rule' );

foreach ( array(
	array( '/pl/register/', iarf_network_prefixed_register_rule() ),
	array( '/pl/register', iarf_network_prefixed_register_rule() ),
	array( '/de/register/?ref=a%26b', iarf_network_prefixed_register_rule() ),
	array( '/pl/network/google-onboarding/', iarf_network_prefixed_onboarding_rule() ),
	array( '/de/network/google-onboarding', iarf_network_prefixed_onboarding_rule() ),
) as list( $uri, $rule ) ) {
	reset_request();
	$GLOBALS['wp'] = (object) array( 'matched_rule' => $rule );
	$vars          = prefixed_request( $uri );
	check( array( 'iarf_network_app' => '1' ) === $vars, 'a launched prefixed guest page must keep its query vars: ' . $uri );
	check( ! iarf_network_is_prefixed_not_found(), 'a launched prefixed guest page must not be a 404: ' . $uri );
	iarf_network_handle_prefixed_course_request();
	check( in_array( iarf_network_content_language(), array( 'pl', 'de' ), true ), 'a launched prefixed guest page must publish its language: ' . $uri );
	check( array() === $GLOBALS['iarf_test_redirects'] && array() === $GLOBALS['iarf_test_status'], 'a launched prefixed guest page must neither redirect nor set a status: ' . $uri );
}
reset_request();
$GLOBALS['iarf_test_nocache'] = 0;
$_SERVER['REQUEST_URI'] = '/pl/register/';
prefixed_request( '/pl/register/' );
iarf_network_handle_prefixed_course_request();
check( iarf_network_request_is_register_shell(), 'the accepted prefixed registration page must be the register shell' );
check( 1 === ( $GLOBALS['iarf_test_nocache'] ?? 0 ), 'the accepted prefixed registration page must be sent as not cacheable, like the bare page' );
check( iarf_network_bare_request_path( '/pl/network/google-onboarding/' ) === '/network/google-onboarding/', 'the accepted prefix must come off the sign-up path' );

// An unlaunched or encoded prefix is a 404 that cannot claim the shell.
foreach ( array(
	array( '/hu/register/', iarf_network_prefixed_register_rule() ),
	array( '/hu/network/google-onboarding/', iarf_network_prefixed_onboarding_rule() ),
	array( '/p%6C/register/', iarf_network_prefixed_register_rule() ),
	array( '/p%6C/network/google-onboarding/', iarf_network_prefixed_onboarding_rule() ),
) as list( $uri, $rule ) ) {
	reset_request();
	$GLOBALS['wp'] = (object) array( 'matched_rule' => $rule );
	$vars          = prefixed_request( $uri );
	check( array( 'error' => '404' ) === $vars, 'an unlaunched or encoded prefix on a guest page must be a 404: ' . $uri );
	check( false === iarf_network_request_is_register_shell(), 'a rejected guest page must not become the register shell: ' . $uri );
	iarf_network_handle_prefixed_course_request();
	check( null === iarf_network_content_language(), 'a rejected guest page must not publish a language: ' . $uri );
}

// A signed-in member is sent to the bare registration page, temporarily, without a language; the sign-up page is still theirs to use.
reset_request();
$GLOBALS['iarf_test_logged_in'] = true;
$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_register_rule() );
try {
	prefixed_request( '/pl/register/' );
	iarf_network_handle_prefixed_course_request();
	check( false, 'a member on the prefixed registration page must be redirected' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 302 === $redirect->status && home_url( '/register/' ) === $redirect->location, 'a member must go to the bare registration page with a temporary redirect' );
}
check( null === iarf_network_content_language(), 'a member redirected from registration must not publish a language' );
reset_request();
$GLOBALS['iarf_test_logged_in'] = true;
$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_onboarding_rule() );
check( array( 'iarf_network_app' => '1' ) === prefixed_request( '/pl/network/google-onboarding/' ), 'a member completing a profile must reach the prefixed sign-up page' );
iarf_network_handle_prefixed_course_request();
check( 'pl' === iarf_network_content_language() && array() === $GLOBALS['iarf_test_redirects'], 'the prefixed sign-up page must stay open to a signed-in member' );
reset_request();

// Registration needs no course, LMS gate or catalogue: it is accepted with public reads off.
reset_request();
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_register_rule() );
check( array( 'iarf_network_app' => '1' ) === prefixed_request( '/pl/register/' ), 'registration must not depend on the LMS public reads gate' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';

// The address of registration and its language versions.
reset_request();
check( array( 'de' => home_url( '/de/register/' ), 'pl' => home_url( '/pl/register/' ) ) === iarf_network_prefixed_register_urls(), 'every launched language must have a registration page, in launch order' );
check( home_url( '/register' ) === iarf_network_register_url(), 'a bare page must link the bare registration page' );
iarf_network_set_content_language( 'pl' );
check( home_url( '/pl/register/' ) === iarf_network_register_url(), 'a prefixed page must link registration in its language' );
// A translated site page (not a Network route) names its language through Site Platform's chrome language.
if ( ! class_exists( 'IARF_Site_Localisation' ) ) {
	final class IARF_Site_Localisation {
		public static function chrome_language(): string {
			return (string) ( $GLOBALS['iarf_test_chrome_language'] ?? '' );
		}
	}
}
reset_request();
$GLOBALS['iarf_test_chrome_language'] = 'pl';
check( home_url( '/pl/register/' ) === iarf_network_register_url(), 'a translated site page must link registration in its chrome language' );
$GLOBALS['iarf_test_chrome_language'] = 'DE';
check( home_url( '/de/register/' ) === iarf_network_register_url(), 'the chrome language must be matched whatever its case' );
// This fixture launches pl and de only, so hu is a prefix language it leaves unlaunched (production launches all six). Launching it must give its page.
$GLOBALS['iarf_test_chrome_language'] = 'hu';
check( home_url( '/register' ) === iarf_network_register_url(), 'a chrome language this fixture leaves unlaunched must link the bare page' );
// A language is launched when it is declared and enabled in the language registry.
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de', 'hu' );
$GLOBALS['iarf_test_registry'] = array( 'en', 'pl', 'de', 'hu' );
unset( $GLOBALS['iarf_network_declared_content_languages_cache'], $GLOBALS['iarf_network_public_content_languages_cache'] );
check( home_url( '/hu/register/' ) === iarf_network_register_url(), 'a Hungarian site page must link /hu/register/ once Hungarian is launched' );
check( home_url( '/hu/register/' ) === ( iarf_network_prefixed_register_urls()['hu'] ?? '' ), 'a launched Hungarian must have a registration page' );
check( home_url( '/hu/register/' ) === iarf_network_filter_app_equivalent_url( null, home_url( '/register/' ), 'hu' ), 'a launched Hungarian must map the registration link' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );
$GLOBALS['iarf_test_registry'] = array( 'en', 'pl', 'de' );
unset( $GLOBALS['iarf_network_declared_content_languages_cache'], $GLOBALS['iarf_network_public_content_languages_cache'] );
$GLOBALS['iarf_test_chrome_language'] = '';
check( home_url( '/register' ) === iarf_network_register_url(), 'a bare site page must link the bare page' );
$GLOBALS['iarf_test_chrome_language'] = 'de';
iarf_network_set_content_language( 'pl' );
check( home_url( '/pl/register/' ) === iarf_network_register_url(), 'a Network page must keep the language it was accepted in over the chrome language' );
$GLOBALS['iarf_test_chrome_language'] = '';
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array();
check( array() === iarf_network_prefixed_register_urls(), 'with no launched language registration has no equivalents' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );

// Links to registration from a translated page: query and fragment survive, and anything else is left alone.
reset_request();
check( home_url( '/pl/register/' ) === iarf_network_filter_app_equivalent_url( null, home_url( '/register/' ), 'pl' ), 'a link to registration must map to the prefixed page' );
check( home_url( '/pl/register/' ) === iarf_network_filter_app_equivalent_url( null, home_url( '/register' ), 'pl-PL' ), 'a link without the slash, or with a regional tag, must map' );
check( home_url( '/de/register/' ) . '?ref=a%26b#form' === iarf_network_filter_app_equivalent_url( null, home_url( '/register/?ref=a%26b#form' ), 'de' ), 'the query and fragment of a registration link must be kept' );
check( null === iarf_network_filter_app_equivalent_url( null, home_url( '/register/' ), 'hu' ), 'an unlaunched language must leave the registration link alone' );
check( null === iarf_network_filter_app_equivalent_url( null, home_url( '/register/x/' ), 'pl' ), 'a path below registration must be left alone' );
check( null === iarf_network_filter_app_equivalent_url( null, home_url( '/registered/' ), 'pl' ), 'a similar path must be left alone' );

// The registration page lists its versions for the theme's language control and the saved-language forwarder.
$register_alternates = array(
	'en'        => home_url( '/register/' ),
	'de'        => home_url( '/de/register/' ),
	'pl'        => home_url( '/pl/register/' ),
	'x-default' => home_url( '/register/' ),
);
reset_request();
$_SERVER['REQUEST_URI'] = '/register/';
check( iarf_network_is_register_route(), 'the bare registration page must be the register route' );
$document = iarf_network_build_register_seo_document( base_document() );
check( home_url( '/register/' ) === $document['canonical'] && $register_alternates === $document['alternates'], 'the bare registration page must be its own canonical and list every version' );
check( ! isset( $document['og_locale'] ) && false === $document['robots']['noindex'], 'the bare registration page must keep its base locale and indexing' );
$GLOBALS['iarf_test_logged_in'] = true;
check( base_document() === iarf_network_build_register_seo_document( base_document() ), 'a signed-in member must get no language versions of the registration page' );
$GLOBALS['iarf_test_logged_in'] = false;
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/register/';
iarf_network_set_content_language( 'pl' );
check( iarf_network_is_register_route(), 'the accepted prefixed registration page must be the register route' );
$document = iarf_network_build_register_seo_document( base_document() );
check( home_url( '/pl/register/' ) === $document['canonical'] && $register_alternates === $document['alternates'], 'the prefixed registration page must be its own canonical with the same versions' );
check( 'pl_PL' === $document['og_locale'] && array( 'en_GB', 'de_DE' ) === $document['og_locale_alternates'], 'the prefixed registration page must name its Open Graph locale' );
check( false === $document['robots']['noindex'], 'registration indexing must be left as the page had it' );
$filtered = iarf_lms_filter_non_course_seo_document( base_document() );
check( $document['canonical'] === $filtered['canonical'] && $document['alternates'] === $filtered['alternates'], 'the document filter must build the registration document for a request that is no course' );
reset_request();
$_SERVER['REQUEST_URI'] = '/register-wide/';
check( ! iarf_network_is_register_route(), 'a path that merely starts with register must not be the register route' );
reset_request();
$_SERVER['REQUEST_URI'] = '/hu/register/';
$GLOBALS['wp'] = (object) array( 'matched_rule' => iarf_network_prefixed_register_rule() );
prefixed_request( '/hu/register/' );
check( ! iarf_network_is_register_route(), 'a rejected prefixed registration page must not be the register route' );
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/google-onboarding/';
iarf_network_set_content_language( 'pl' );
$filtered = iarf_lms_filter_non_course_seo_document( base_document() );
check( true === $filtered['robots']['noindex'] && '' === $filtered['canonical'], 'the prefixed sign-up page must stay out of the index like its bare page' );
reset_request();
$_SERVER['REQUEST_URI'] = '/network/google-onboarding/';
$filtered = iarf_lms_filter_non_course_seo_document( base_document() );
check( true === $filtered['robots']['noindex'] && '' === $filtered['canonical'], 'the bare sign-up page must stay out of the index' );


/* ---------------------------------------------------------------- 10. REST projection */

reset_request();
$response = clone $main;
iarf_network_annotate_course_equivalents( $response );
$expected_equivalents = iarf_network_course_equivalents( $main );
check(
	$expected_equivalents === (array) $response->equivalents,
	'the course read must expose its equivalents'
);
check( $bare_url === $response->bare_url, 'the course read must expose the bare URL' );
check( json_encode( $expected_equivalents ) === json_encode( $response->equivalents ), 'a non-empty equivalents map must serialize as an object' );

reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array();
$empty = clone $main;
iarf_network_annotate_course_equivalents( $empty );
check( '{}' === json_encode( $empty->equivalents ), 'no equivalents must serialize as {}' );
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );

// A list read annotates only when it asks: the prefixed catalogue sends equivalents=1.
reset_request();
check( ! iarf_network_list_read_wants_equivalents( null, 'pl' ), 'a list read without the flag must not annotate, whatever its language' );
check( ! iarf_network_list_read_wants_equivalents( '0', 'pl' ) && ! iarf_network_list_read_wants_equivalents( 'false', 'pl' ), 'a false flag must not annotate' );
check( ! iarf_network_list_read_wants_equivalents( array( '1' ), 'pl' ), 'a malformed flag must not annotate' );
check( ! iarf_network_list_read_wants_equivalents( '1', 'en-US' ) && ! iarf_network_list_read_wants_equivalents( '1', '' ), 'the flag must need a prefix language' );
check( ! iarf_network_list_read_wants_equivalents( '1', 'hu' ), 'the flag must need a launched language' );
check( iarf_network_list_read_wants_equivalents( '1', 'pl' ) && iarf_network_list_read_wants_equivalents( 'true', 'pl-PL' ), 'the prefixed catalogue flag must annotate' );

$controller = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
check( 2 === substr_count( $controller, "function_exists( 'iarf_network_annotate_course_equivalents' )" ), 'the public course read must annotate equivalents on its published and preview returns' );
check( str_contains( $controller, "iarf_network_list_read_wants_equivalents( \$request->get_param( 'equivalents' ), \$requested )" ), 'the list read must decide from its equivalents and lang arguments' );
$list_annotation = strpos( $controller, "if ( \$annotate_equivalents ) {\n                    iarf_network_annotate_course_equivalents( \$course );" );
check( false !== $list_annotation && $list_annotation < strpos( $controller, '$this->localization_service->enrich_course_response( $course, $requested' ), 'the list read must annotate before enrichment drops the published records' );
check( 1 === substr_count( $controller, 'iarf_network_annotate_course_equivalents( $course );' ), 'the list read must annotate in one place only' );

/* ---------------------------------------------------------------- 11. app settings */

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localisation.php';

reset_request();
$GLOBALS['iarf_test_determined_locale'] = 'pl_PL';
$GLOBALS['iarf_test_user_locale']       = 'de_DE';
check( 'pl-PL' === iarf_network_frontend_interface_locale(), 'a visitor must get the request locale the prefix set' );
$GLOBALS['iarf_test_logged_in'] = true;
$GLOBALS['iarf_test_user_meta'][7]['locale'] = 'de_DE';
check( 'de-DE' === iarf_network_frontend_interface_locale( 7 ), 'a member who chose a language must keep it' );
$GLOBALS['iarf_test_current_user_id'] = 7;
check( 'de-DE' === iarf_network_frontend_interface_locale(), 'the current member must be found without an argument' );
$GLOBALS['iarf_test_user_meta'][7]['locale'] = '';
check( 'pl-PL' === iarf_network_frontend_interface_locale( 7 ), 'a member without a stored language must get the request locale' );
$GLOBALS['iarf_test_logged_in'] = false;
unset( $GLOBALS['iarf_test_determined_locale'], $GLOBALS['iarf_test_user_locale'], $GLOBALS['iarf_test_current_user_id'] );
$GLOBALS['iarf_test_user_meta'] = array();

// The guide link. The theme answers apply_filters( 'iarf_network_guide_url', '' ) with the
// guide page's absolute English address, or '' when the site has none.
reset_request();
check( '' === iarf_network_guide_page_url() && '' === iarf_network_guide_url(), 'without a guide page there is no guide link' );
$GLOBALS['iarf_test_filters']['iarf_network_guide_url'][10][] = static fn( $url ) => '' === $url ? 'https://iarf.test/network-guide/' : 'unexpected';
check( 'https://iarf.test/network-guide/' === iarf_network_guide_page_url(), 'the guide page address comes from the theme, which is asked with an empty string' );
check( 'https://iarf.test/network-guide/' === iarf_network_guide_url(), 'a bare page in English links the English guide' );
$GLOBALS['iarf_test_determined_locale'] = 'pl_PL';
check( 'https://iarf.test/pl/network-guide/' === iarf_network_guide_url(), 'a visitor whose request is Polish gets the Polish guide' );
$GLOBALS['iarf_test_logged_in']              = true;
$GLOBALS['iarf_test_current_user_id']        = 7;
$GLOBALS['iarf_test_user_meta'][7]['locale'] = 'de_DE';
$GLOBALS['iarf_test_user_locale']            = 'de_DE';
check( 'https://iarf.test/de/network-guide/' === iarf_network_guide_url(), 'a member who chose German gets the German guide on a bare page' );
iarf_network_set_content_language( 'pl' );
check( 'https://iarf.test/pl/network-guide/' === iarf_network_guide_url(), 'the language of a prefixed page wins over the account language' );
reset_request();
$GLOBALS['iarf_test_logged_in']              = true;
$GLOBALS['iarf_test_user_meta'][7]['locale'] = 'hu_HU';
$GLOBALS['iarf_test_user_locale']            = 'hu_HU';
check( 'https://iarf.test/network-guide/' === iarf_network_guide_url(), 'a language this fixture leaves unlaunched gets the English guide' );
$GLOBALS['iarf_test_filters']['iarf_network_guide_url'][10] = array( static fn( $url ) => 'https://elsewhere.test/network-guide/' );
check( '' === iarf_network_guide_page_url() && '' === iarf_network_guide_url(), 'a guide address on another site is never linked' );
$GLOBALS['iarf_test_filters']['iarf_network_guide_url'][10] = array( static fn( $url ) => array( 'https://iarf.test/network-guide/' ) );
check( '' === iarf_network_guide_url(), 'a malformed answer gives no link' );
unset( $GLOBALS['iarf_test_filters']['iarf_network_guide_url'], $GLOBALS['iarf_test_determined_locale'], $GLOBALS['iarf_test_user_locale'], $GLOBALS['iarf_test_current_user_id'] );
$GLOBALS['iarf_test_logged_in'] = false;
$GLOBALS['iarf_test_user_meta'] = array();
reset_request();

// The app links the prefixed catalogue only when this prefix has one.
reset_request();
check( false === iarf_network_prefixed_catalogue_for_request(), 'a bare request must not claim a prefixed catalogue' );
iarf_network_set_content_language( 'pl' );
check( true === iarf_network_prefixed_catalogue_for_request(), 'a prefixed request must report its catalogue while public reads are on' );
reset_request();
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '0';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array( 41 );
iarf_network_set_content_language( 'pl' );
check( false === iarf_network_prefixed_catalogue_for_request(), 'a canary course page must not claim a prefixed catalogue' );
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_reads_enabled'] = '1';
$GLOBALS['iarf_test_options']['iarf_lms_localized_public_canary_course_ids'] = array();
check(
	str_contains( $bootstrap, "'prefixed_catalogue' => function_exists( 'iarf_network_prefixed_catalogue_for_request' ) && iarf_network_prefixed_catalogue_for_request()," ),
	'the app settings must say whether the prefix has a catalogue'
);
check(
	str_contains( $bootstrap, "'register_url' => function_exists( 'iarf_network_register_url' ) ? iarf_network_register_url() : home_url( '/register' )," )
		&& str_contains( $bootstrap, "\$register_url = function_exists( 'iarf_network_register_url' ) ? iarf_network_register_url() : home_url( '/register' );" ),
	'the app settings and the sign-in prompt must link registration in the accepted language'
);
check(
	str_contains( $bootstrap, '$interface_locale = iarf_network_frontend_interface_locale( $current_user );' )
		&& str_contains( $bootstrap, "'locale' => \$interface_locale," )
		&& str_contains( $bootstrap, "'interface_language' => \$interface_locale," ),
	'the app settings must take locale and interface_language from the request-aware helper'
);
check(
	str_contains( iarf_lms_course_article_html( $main ), "href='" . iarf_network_catalogue_url() . "'" ),
	'the no-script back link must name the catalogue in the accepted language'
);

/* ---------------------------------------------------------------- done */

echo "Course equivalents test passed.\n";

/**
 * JSON helper for assertions that only need a readable string.
 *
 * @param mixed $value Value.
 * @return string
 */
function wp_json_encode_safe( $value ): string {
	$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	return false === $encoded ? '' : $encoded;
}
