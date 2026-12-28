<?php

/**
 * Public event equivalents: the rule, prefixed routes, SEO parity and sitemap.
 *
 * One process, explicit resets: the Calendar memoises the launch set, the
 * route, each event's resolution and the sitemap entries for the request,
 * exactly as WordPress expects.
 */

declare(strict_types=1);
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
        return $string;
    }
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

const IARF_CAL_EQUIVALENTS_FIXTURE_PAGE = 77;

$GLOBALS['iarf_test_options']       = array();
$GLOBALS['iarf_test_filters']       = array();
$GLOBALS['iarf_test_redirects']     = array();
$GLOBALS['iarf_test_status']        = array();
$GLOBALS['iarf_test_is_404']        = false;
$GLOBALS['iarf_test_pages']         = array();
$GLOBALS['iarf_test_registry']      = array( 'en', 'pl', 'de', 'ja' );
$GLOBALS['iarf_test_event_rows']    = array();
$GLOBALS['iarf_test_by_slug']       = array();
$GLOBALS['iarf_test_translations']  = array();
$GLOBALS['iarf_test_sitemap_base_rows'] = array();
$GLOBALS['iarf_test_db_log']        = array();
$GLOBALS['iarf_test_db_error']      = false;
$GLOBALS['iarf_test_rewrite_rules'] = array();
$GLOBALS['iarf_test_rewrite_flushes'] = 0;

final class Iarf_Test_Redirect extends RuntimeException {
	public function __construct( public string $location, public int $status ) {
		parent::__construct( 'redirect' );
	}
}

/* ---------------------------------------------------------------- WordPress */

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['iarf_test_filters'][ $tag ][ (int) $priority ][] = array( 'callback' => $callback, 'args' => $accepted_args );
	return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function remove_action( $tag, $callback, $priority = 10 ) {
	if ( ! isset( $GLOBALS['iarf_test_filters'][ $tag ][ (int) $priority ] ) ) {
		return false;
	}
	$kept = array();
	foreach ( $GLOBALS['iarf_test_filters'][ $tag ][ (int) $priority ] as $entry ) {
		if ( $entry['callback'] !== $callback ) {
			$kept[] = $entry;
		}
	}
	$GLOBALS['iarf_test_filters'][ $tag ][ (int) $priority ] = $kept;
	return true;
}

// The site configures its address prefixes through the filter; these tests read a site with the six prefixes.
add_filter( 'iarf_network_prefix_languages', static fn( $value ) => array( 'de', 'hi', 'hu', 'ja', 'nl', 'pl' ) );

function apply_filters( $tag, $value, ...$args ) {
	$callbacks = $GLOBALS['iarf_test_filters'][ $tag ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $by_priority ) {
		foreach ( $by_priority as $entry ) {
			$value = ( $entry['callback'] )( $value, ...$args );
		}
	}
	return $value;
}

function remove_all_filters( $tag ) {
	unset( $GLOBALS['iarf_test_filters'][ $tag ] );
}

/** Run the registered wp_head callbacks and return everything they print. */
function run_wp_head(): string {
	$callbacks = $GLOBALS['iarf_test_filters']['wp_head'] ?? array();
	ksort( $callbacks );
	ob_start();
	foreach ( $callbacks as $by_priority ) {
		foreach ( $by_priority as $entry ) {
			( $entry['callback'] )();
		}
	}
	return (string) ob_get_clean();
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

function get_permalink( $post_id = 0 ) {
	$page = $GLOBALS['iarf_test_pages'][ (int) $post_id ] ?? null;
	return $page ? home_url( '/' . trim( (string) $page->uri, '/' ) . '/' ) : '';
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
	$title = rawurlencode( rawurldecode( $title ) );
	return trim( strtolower( preg_replace( '/[^%a-z0-9_-]+/', '-', $title ) ), '-' );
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

function esc_attr( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_url( $value ) {
	return (string) $value;
}

function esc_url_raw( $value ) {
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

function mysql2date( $format, $date, $translate = true ) {
	return (string) $date;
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
	}
	foreach ( $args as $key => $value ) {
		$query[ $key ] = $value;
	}
	$pairs = array();
	foreach ( $query as $key => $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$pairs[] = $key . '=' . $item;
			}
			continue;
		}
		$pairs[] = $key . '=' . $value;
	}
	$base = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' );
	return array() === $pairs ? $base : $base . '?' . implode( '&', $pairs );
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

function get_query_var( $var, $default = '' ) {
	return $GLOBALS['wp_query'] instanceof WP_Query ? $GLOBALS['wp_query']->get( $var, $default ) : $default;
}

function status_header( $code ) {
	$GLOBALS['iarf_test_status'][] = (int) $code;
}

function nocache_headers() {}

function is_user_logged_in() {
	return false;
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

function current_user_can( $capability ) {
	return false;
}

function get_current_user_id() {
	return 0;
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
	return trim( strip_tags( (string) $text ) );
}

function wp_kses( $value, array $allowed = array(), array $protocols = array() ): string {
	return (string) $value;
}

function wp_html_excerpt( $text, $length, $more = '' ) {
	$text = (string) $text;
	return strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text;
}

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_data(): array {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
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

final class IARF_LMS_Localization_Service {
	public static function normalize_language( $value ) {
		$value = trim( str_replace( '_', '-', (string) $value ) );
		if ( '' === $value || 'und' === strtolower( $value ) ) {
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
}

/** The course record an LMS-published event reads; its snapshot comes through the real reader. */
final class IARF_Course_Service {
	public function get_course_record( $course_id ) {
		$course = $GLOBALS['iarf_test_lms_courses'][ (int) $course_id ] ?? null;
		return is_array( $course ) ? (object) $course : null;
	}
}

function wp_kses_post( $value ) {
	return (string) $value;
}

/* ---------------------------------------------------------------- Calendar doubles */

final class IARF_Cal_Database {
	public static function get_event_by_slug_with_category( $slug ) {
		$slug = sanitize_title( rawurldecode( (string) $slug ) );
		$id   = $GLOBALS['iarf_test_by_slug'][ $slug ] ?? 0;
		if ( ! $id ) {
			return null;
		}
		return iarf_test_event_object( (int) $id );
	}

	public static function get_event_organisers( $event ) {
		return array( 'IARF' );
	}
}

final class IARF_Cal_Helpers {
	public static function get_event_url( $event ) {
		$base = trim( (string) get_option( 'iarf_cal_event_url_base', 'event' ), '/' );
		if ( '' === $base ) {
			$base = 'event';
		}
		if ( empty( $event->slug ) ) {
			return '#';
		}
		$default_page_id = get_option( 'iarf_cal_default_page', 0 );
		if ( $default_page_id ) {
			return trailingslashit( rtrim( get_permalink( $default_page_id ), '/' ) ) . trailingslashit( $base ) . $event->slug . '/';
		}
		return home_url( trailingslashit( '/' . $base . '/' . $event->slug ) );
	}

	public static function prepare_event_for_display( $event ) {
		$event->event_url = self::get_event_url( $event );
		$event->organisers = array();
		// Like wpautop(wp_kses_post()), the projection never returns the stored text.
		if ( ! empty( $event->description ) ) {
			$event->description = rtrim( (string) $event->description ) . "\n";
		}
		return $event;
	}
}

/* ---------------------------------------------------------------- database */

function iarf_test_int_list( string $sql ): array {
	if ( 1 !== preg_match( '/\bid IN \(([^)]*)\)/', $sql, $matches ) ) {
		return array();
	}
	return array_values( array_filter( array_map( 'intval', explode( ',', $matches[1] ) ) ) );
}

function iarf_test_string_list( string $sql ): array {
	if ( 1 !== preg_match( '/\brecurrence_id IN \(([^)]*)\)/', $sql, $matches ) ) {
		return array();
	}
	return array_values( array_map( static fn( $value ) => trim( $value, "'\" " ), explode( ',', $matches[1] ) ) );
}

final class Event_Equivalents_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return (string) preg_replace_callback(
			'/%([isd])/i',
			static function ( $matches ) use ( &$index, $args ) {
				$value = $args[ $index++ ] ?? '';
				if ( 'i' === strtolower( $matches[1] ) ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				if ( 'd' === strtolower( $matches[1] ) ) {
					return (string) (int) $value;
				}
				return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
			},
			$query
		);
	}

	public function get_results( $sql, $output = null ) {
		$sql = (string) $sql;
		$GLOBALS['iarf_test_db_log'][] = $sql;
		$this->last_error = '';
		$fail_on = (string) ( $GLOBALS['iarf_test_db_error_on'] ?? '' );
		if ( ! empty( $GLOBALS['iarf_test_db_error'] ) || ( '' !== $fail_on && str_contains( $sql, $fail_on ) ) ) {
			$this->last_error = 'injected database error';
			return false;
		}
		if ( str_contains( $sql, 'FROM `wp_iarf_content_translations`' ) ) {
			$rows = array_values( $GLOBALS['iarf_test_translations'] );
			if ( 1 === preg_match( '/source_key IN \(([^)]*)\)/', $sql, $matches ) ) {
				$keys = array_map( static fn( $value ) => trim( $value, "'\" " ), explode( ',', $matches[1] ) );
				$rows = array_values( array_filter( $rows, static fn( $row ) => in_array( (string) $row['source_key'], $keys, true ) ) );
			}
			return $rows;
		}
		if ( str_contains( $sql, 'FROM `wp_iarf_cal_events`' ) ) {
			$ids  = iarf_test_int_list( $sql );
			$rows = array();
			foreach ( $ids as $id ) {
				if ( isset( $GLOBALS['iarf_test_event_rows'][ $id ] ) ) {
					$rows[] = $GLOBALS['iarf_test_event_rows'][ $id ];
				}
			}
			return $rows;
		}
		if ( str_contains( $sql, 'FROM wp_iarf_cal_events' ) && str_contains( $sql, "source_type = 'iarf_lms'" ) ) {
			return array_values(
				array_filter(
					$GLOBALS['iarf_test_event_rows'],
					static fn( $row ) => 'iarf_lms' === (string) ( $row['source_type'] ?? '' )
						&& 'approved' === (string) $row['status']
						&& in_array( (string) $row['event_type'], array( 'single', 'parent' ), true )
						&& (int) ( $row['source_sub_id'] ?? 0 ) > 0
						&& '' !== (string) $row['slug']
				)
			);
		}
		if ( str_contains( $sql, 'FROM wp_iarf_cal_events' ) ) {
			if ( str_contains( $sql, 'SELECT slug, updated_at' ) ) {
				return $GLOBALS['iarf_test_sitemap_base_rows'];
			}
			$ids         = iarf_test_int_list( $sql );
			$recurrences = iarf_test_string_list( $sql );
			$rows        = array();
			foreach ( $GLOBALS['iarf_test_event_rows'] as $row ) {
				$matches_id = in_array( (int) $row['id'], $ids, true );
				$matches_recurrence = array() !== $recurrences && in_array( (string) ( $row['recurrence_id'] ?? '' ), $recurrences, true );
				if ( $matches_id || $matches_recurrence ) {
					$rows[] = $row;
				}
			}
			return $rows;
		}
		return array();
	}

	public function get_var( $sql ) {
		$GLOBALS['iarf_test_db_log'][] = (string) $sql;
		$this->last_error = '';
		if ( str_contains( (string) $sql, 'SELECT r.payload FROM wp_iarf_lms_courses' ) && 1 === preg_match( '/c\.id = (\d+)/', (string) $sql, $matches ) ) {
			$GLOBALS['iarf_test_lms_snapshot_reads'][] = (int) $matches[1];
			$snapshot = $GLOBALS['iarf_test_lms_snapshots'][ (int) $matches[1] ] ?? null;
			return is_array( $snapshot ) ? (string) json_encode( $snapshot ) : null;
		}
		if ( str_contains( (string) $sql, 'iarf_lms_course_revisions' ) ) {
			return $GLOBALS['iarf_test_lms_published_at'] ?? null;
		}
		if ( str_contains( (string) $sql, 'COUNT(*)' ) ) {
			return (string) count( $GLOBALS['iarf_test_sitemap_base_rows'] );
		}
		return null;
	}
}

$GLOBALS['wpdb'] = new Event_Equivalents_Test_DB();

/* ---------------------------------------------------------------- plugin */

function check_early( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Event equivalents test failed: {$message}\n" );
		exit( 1 );
	}
}

function iarf_network_name(): string { return 'Example Network'; }
function iarf_network_short_name(): string { return 'Example'; }
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-event-equivalents.php';
// The real composition of an LMS event title, the one publication uses.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/seo-handler.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-event-language.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-query.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-seo.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-equivalents.php';
// Production loads the service lazily through the plugin autoloader, whose
// naming scheme cannot find Calendar classes. The same rule applies here, so a
// class that only an eager include used to provide shows up as missing.
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'IARF_' ) ) {
			return;
		}
		$file = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-' . strtolower( str_replace( '_', '-', substr( $class, 5 ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);
check_early( ! class_exists( 'IARF_Event_Translation_Service', false ), 'the service must not be loaded before an equivalent is resolved' );
// The fixtures hash source text themselves; the code under test never names the contract.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';

/** The Calendar's own slug reader, extracted from the runtime file it lives in. */
$calendar_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php' );

/* ---------------------------------------------------------------- helpers */

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Event equivalents test failed: {$message}\n" );
		exit( 1 );
	}
}

function is_singular( $post_types = '' ) {
	return false;
}

// The Calendar runtime owns the slug reader; only that function is needed here.
$slug_reader = extract_function( $calendar_source, 'iarf_cal_get_requested_event_slug' );
check( '' !== $slug_reader, 'the Calendar slug reader must be found' );
eval( $slug_reader );
unset( $slug_reader );

function iarf_test_event_object( int $id ) {
	$row = $GLOBALS['iarf_test_event_rows'][ $id ] ?? array();
	return (object) $row;
}

function reset_request(): void {
	$GLOBALS['wp_query'] = new WP_Query();
	$GLOBALS['iarf_test_redirects'] = array();
	$GLOBALS['iarf_test_status'] = array();
	$GLOBALS['iarf_test_is_404'] = false;
	$GLOBALS['iarf_test_db_log'] = array();
	$GLOBALS['iarf_test_db_error'] = false;
	$GLOBALS['iarf_test_db_error_on'] = '';
	unset( $GLOBALS['wp'] );
	$GLOBALS['iarf_test_rewrite_rules'] = array();
	$GLOBALS['iarf_test_rewrite_flushes'] = 0;
	$_GET = array();
	unset( $_SERVER['REQUEST_URI'] );
	remove_all_filters( 'iarf_public_content_languages' );

	iarf_cal_reset_event_equivalents();
	iarf_cal_reset_current_event_for_seo();
	iarf_network_set_content_language( null );
	unset(
		$GLOBALS['iarf_network_public_content_languages_cache'],
		$GLOBALS['iarf_network_declared_content_languages_cache'],
		$GLOBALS['iarf_network_equivalents_cache'],
		$GLOBALS['iarf_network_accepted_content_language'],
		$GLOBALS['iarf_cal_current_event_for_seo'],
		$GLOBALS['iarf_cal_display_projection_cache'],
		$GLOBALS['iarf_network_lms_event_courses'],
		$GLOBALS['iarf_network_lms_event_snapshots']
	);
	$GLOBALS['iarf_test_lms_snapshot_reads'] = array();

	$GLOBALS['iarf_test_options']['iarf_cal_default_page'] = IARF_CAL_EQUIVALENTS_FIXTURE_PAGE;
	$GLOBALS['iarf_test_options']['iarf_cal_event_url_base'] = 'event';
	$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl', 'de' );
	$GLOBALS['iarf_test_options']['iarf_content_translations_schema_version'] = 2;
	$GLOBALS['iarf_test_options']['iarf_activity_translations_schema_version'] = 2;
	$GLOBALS['iarf_test_options']['iarf_event_translations_enabled'] = true;
}

function check_db_queries_after( int $before, string $message ): void {
	check( $before === count( $GLOBALS['iarf_test_db_log'] ), $message );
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

function extract_function( string $source, string $name ): string {
	$start = strpos( $source, 'function ' . $name . '(' );
	if ( false === $start ) {
		return '';
	}
	$brace = strpos( $source, '{', $start );
	if ( false === $brace ) {
		return '';
	}
	$depth = 0;
	$length = strlen( $source );
	for ( $index = $brace; $index < $length; $index++ ) {
		if ( '{' === $source[ $index ] ) {
			++$depth;
		} elseif ( '}' === $source[ $index ] ) {
			--$depth;
			if ( 0 === $depth ) {
				return substr( $source, $start, $index - $start + 1 );
			}
		}
	}
	return '';
}

function event_source_hash( array $row ): string {
	$language = iarf_cal_event_content_language( $row );
	return IARF_Translation_Contract_V1::fingerprint(
		array(
			'title'           => (string) $row['title'],
			'description'     => (string) $row['description'],
			'source_language' => $language,
		)
	);
}

function publish_translation( string $key, string $language, string $title, string $html, string $source_hash, string $published_at = '2026-03-01 12:00:00' ): void {
	$GLOBALS['iarf_test_translations'][ $key . '|' . $language ] = array(
		'source_kind'        => 'cal_event',
		'source_key'         => $key,
		'target_language'    => $language,
		'working_revision'   => 1,
		'published_revision' => 1,
		'state_json'         => (string) json_encode(
			array(
				'working'   => null,
				'published' => array(
					'title'        => $title,
					'html'         => $html,
					'source_hash'  => $source_hash,
					'revision'     => 1,
					'published_by' => 1,
					'published_at' => $published_at,
				),
				'receipts'  => array(),
			)
		),
		'updated_at'         => $published_at,
	);
}

function seed_event( int $id, string $slug, array $overrides = array() ): array {
	$row = array_merge(
		array(
			'id'               => $id,
			'slug'             => $slug,
			'title'            => 'Event ' . $id,
			'description'      => '<p>Body ' . $id . '</p>',
			'status'           => 'approved',
			'event_type'       => 'single',
			'recurrence_id'    => null,
			'parent_id'        => 0,
			'source_type'      => null,
			'source_id'        => 0,
			'content_language' => null,
			'allowed_users'    => '',
			'working_group_id' => 0,
			'created_at'       => '2026-01-01 10:00:00',
			'updated_at'       => '2026-02-01 10:00:00',
		),
		$overrides
	);
	$GLOBALS['iarf_test_event_rows'][ $id ] = $row;
	if ( '' !== (string) $row['slug'] ) {
		$GLOBALS['iarf_test_by_slug'][ (string) $row['slug'] ] = $id;
	}
	return $row;
}

/* ---------------------------------------------------------------- fixtures */

$GLOBALS['iarf_test_pages'][ IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ] = (object) array(
	'ID'          => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE,
	'post_type'   => 'page',
	'post_status' => 'publish',
	'uri'         => 'events',
);

$main = seed_event(
	5,
	'annual-lecture',
	array(
		'title'       => 'Annual lecture',
		'description' => '<p>Annual lecture body</p>',
	)
);
publish_translation( 'event:5', 'pl', 'Wykład roczny', '<p>Treść wykładu</p>', event_source_hash( $main ) );

$restricted = seed_event( 6, 'members-only', array( 'allowed_users' => '12' ) );
publish_translation( 'event:6', 'pl', 'Tylko dla członków', '<p>Treść</p>', event_source_hash( $restricted ) );

$group = seed_event( 7, 'group-retreat', array( 'working_group_id' => 8 ) );
publish_translation( 'event:7', 'pl', 'Rekolekcje grupowe', '<p>Treść</p>', event_source_hash( $group ) );

$session = seed_event( 8, 'workshop-session', array( 'event_type' => 'session', 'parent_id' => 5 ) );
publish_translation( 'event:8', 'pl', 'Sesja warsztatowa', '<p>Treść</p>', event_source_hash( $session ) );

$pending = seed_event( 9, 'draft-lecture', array( 'status' => 'pending' ) );
publish_translation( 'event:9', 'pl', 'Wersja robocza', '<p>Treść</p>', event_source_hash( $pending ) );

$lms = seed_event( 10, 'lms-lecture', array( 'source_type' => 'iarf_lms', 'source_id' => 301 ) );
publish_translation( 'event:10', 'pl', 'Wykład LMS', '<p>Treść</p>', event_source_hash( $lms ) );

$meeting = seed_event( 11, 'meeting-event', array( 'source_type' => 'iarf_meeting', 'source_id' => 44 ) );
publish_translation( 'event:11', 'pl', 'Spotkanie', '<p>Treść</p>', event_source_hash( $meeting ) );

seed_event( 12, '' );

$polish = seed_event( 13, 'polish-event', array( 'content_language' => 'pl' ) );
publish_translation( 'event:13', 'pl', 'Wydarzenie polskie', '<p>Treść</p>', event_source_hash( $polish ) );

$german = seed_event( 14, 'german-event' );
publish_translation( 'event:14', 'de', 'Deutsche Veranstaltung', '<p>Inhalt</p>', event_source_hash( $german ) );

$edited = seed_event( 15, 'edited-event', array( 'title' => 'Edited title' ) );
publish_translation(
	'event:15',
	'pl',
	'Edytowane wydarzenie',
	'<p>Treść</p>',
	IARF_Translation_Contract_V1::fingerprint(
		array(
			'title'           => 'Original title',
			'description'     => (string) $edited['description'],
			'source_language' => 'en',
		)
	)
);

$series_one = seed_event(
	20,
	'series-lecture-1',
	array(
		'title'         => 'Series lecture',
		'description'   => '<p>Series body</p>',
		'recurrence_id' => 'rec-1',
	)
);
$series_two = seed_event(
	21,
	'series-lecture-2',
	array(
		'title'         => 'Series lecture',
		'description'   => '<p>Series body</p>',
		'recurrence_id' => 'rec-1',
		'updated_at'    => '2026-02-02 10:00:00',
	)
);
$series_three = seed_event(
	22,
	'series-lecture-3',
	array(
		'title'         => 'Series lecture (moved)',
		'description'   => '<p>Series body</p>',
		'recurrence_id' => 'rec-1',
		'updated_at'    => '2026-02-03 10:00:00',
	)
);
publish_translation( 'series:rec-1', 'pl', 'Wykład cykliczny', '<p>Treść serii</p>', event_source_hash( $series_one ) );

$primary_match = seed_event( 23, 'primary-match' );
publish_translation( 'event:23', 'pl-PL', 'Dopasowanie główne', '<p>Treść</p>', event_source_hash( $primary_match ) );

$exact_match = seed_event( 24, 'exact-match' );
publish_translation( 'event:24', 'pl', 'Dokładne dopasowanie', '<p>Treść</p>', event_source_hash( $exact_match ) );
publish_translation( 'event:24', 'pl-PL', 'Dopasowanie regionalne', '<p>Inna treść</p>', str_repeat( 'f', 64 ) );

$GLOBALS['iarf_test_sitemap_base_rows'] = array(
	(object) array( 'slug' => 'annual-lecture', 'updated_at' => '2026-02-01 10:00:00' ),
	(object) array( 'slug' => 'members-only', 'updated_at' => '2026-02-02 10:00:00' ),
);

$bare_main = home_url( '/events/event/annual-lecture/' );
$prefixed_main = home_url( '/pl/events/event/annual-lecture/' );

/* ---------------------------------------------------------------- 0. cold bare page */

// Each production request starts with no classes loaded. The first thing this
// process resolves is a bare page, so nothing has loaded the service (and the
// row reader it requires) yet: the bare page must still resolve from the
// stored row, not from the display-formatted object it is handed.
check( ! class_exists( 'IARF_Event_Translation_Service', false ), 'no equivalent may have been resolved before the cold bare page' );
reset_request();
$_SERVER['REQUEST_URI'] = '/events/event/annual-lecture/';
$GLOBALS['wp_query']->query_vars = array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' );
$served = iarf_cal_get_current_event_for_seo();
check( is_object( $served ) && iarf_test_event_object( (int) $served->id )->description !== $served->description, 'the served bare event must carry display-formatted text' );
$document = iarf_cal_filter_seo_document( base_document() );
check( isset( $document['alternates']['pl'] ), 'a cold bare page must list its Polish alternate' );
check( 2 === count( iarf_cal_filter_language_versions( array( 'sentinel' ) ) ), 'a cold bare page must offer its language list' );

/* ---------------------------------------------------------------- 1. gates */

reset_request();
check( iarf_network_equivalents_helper_ready(), 'a loaded v1 helper must enable event equivalents' );
check( IARF_Public_Equivalents_V1::REVISION >= 1, 'the vendored helper must be the v1 revision' );
check( array( 'pl' => $prefixed_main ) === iarf_cal_event_equivalents( $main ), 'a published Polish translation must be an equivalent' );

// Empty launch set: no equivalents, no query, no sitemap subtype.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array();
$before = count( $GLOBALS['iarf_test_db_log'] );
check( array() === iarf_cal_event_equivalents( $main ), 'an empty launch set must have no equivalents' );
check_db_queries_after( $before, 'an empty launch set must not query the store' );
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'an empty launch set must fail the prefixed route' );
$document = iarf_cal_filter_seo_document( base_document() );
check( ! isset( $document['alternates'] ), 'an empty launch set must print no alternates' );
$provider = new IARF_Cal_Sitemap_Provider();
check( ! array_key_exists( 'event-translations', $provider->get_object_subtypes() ), 'an empty launch set must not list the translation subtype' );

// Store not installed: no query at all.
reset_request();
$GLOBALS['iarf_test_options']['iarf_content_translations_schema_version'] = 0;
$before = count( $GLOBALS['iarf_test_db_log'] );
check( array() === iarf_cal_event_equivalents( $main ), 'a store that is not installed must have no equivalents' );
check_db_queries_after( $before, 'a store that is not installed must not be queried' );
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'a store that is not installed must fail the prefixed route' );
$GLOBALS['iarf_test_is_404'] = false;
$provider = new IARF_Cal_Sitemap_Provider();
check( ! array_key_exists( 'event-translations', $provider->get_object_subtypes() ), 'a store that is not installed must not list the translation subtype' );

// Store installed but switched off: no query, no equivalents.
reset_request();
$GLOBALS['iarf_test_options']['iarf_event_translations_enabled'] = false;
$before = count( $GLOBALS['iarf_test_db_log'] );
check( array() === iarf_cal_event_equivalents( $main ), 'a switched-off store must have no equivalents' );
check_db_queries_after( $before, 'a switched-off store must not be queried' );
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'a switched-off store must fail the prefixed route' );
$document = iarf_cal_filter_seo_document( base_document() );
check( ! isset( $document['alternates'] ), 'a switched-off store must print no alternates' );
$provider = new IARF_Cal_Sitemap_Provider();
check( ! array_key_exists( 'event-translations', $provider->get_object_subtypes() ), 'a switched-off store must not list the translation subtype' );

// Missing helper: a separate process, because the helper is loaded here.
$child = 'define("ABSPATH", ' . var_export( dirname( __DIR__ ) . '/', true ) . ');'
	. 'define("ARRAY_A", "ARRAY_A");'
	. 'function add_filter() {} function add_action() {}'
	. 'function get_option($name, $default = false) { return "iarf_cal_default_page" === $name ? 77 : $default; }'
	. 'function apply_filters( $tag, $value ) { return "iarf_network_prefix_languages" === $tag ? array("de", "hi", "hu", "ja", "nl", "pl") : $value; } function get_locale() { return "en_US"; }'
	. 'function get_post($id) { return (object) array("ID" => 77, "post_type" => "page", "post_status" => "publish"); }'
	. 'function get_page_uri($id) { return "events"; }'
	. 'function absint($value) { return abs((int) $value); }'
	. 'function home_url($path = "") { return "https://iarf.test/" . ltrim((string) $path, "/"); }'
	. 'function wp_parse_url($url, $component = -1) { return -1 === $component ? parse_url((string) $url) : parse_url((string) $url, $component); }'
	. 'function iarf_network_raw_request_path() { return (string) wp_parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); }'
	. 'class IARF_Event_Translation_Service {}'
	. 'require ' . var_export( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-equivalents.php', true ) . ';'
	. '$_SERVER["REQUEST_URI"] = "/pl/events/event/annual-lecture/";'
	. '$event = (object) array("id" => 5, "slug" => "annual-lecture", "title" => "Annual lecture", "description" => "<p>Body</p>", "status" => "approved", "event_type" => "single", "recurrence_id" => null, "source_type" => null, "source_id" => 0, "content_language" => null, "allowed_users" => "", "working_group_id" => 0);'
	. 'echo json_encode(array("equivalents" => iarf_cal_event_equivalents($event), "filter" => iarf_cal_filter_prefixed_event_request(array("page_id" => 1))));';
$output = array();
exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $child ) . ' 2>&1', $output, $child_status );
$decoded = json_decode( implode( '', $output ), true );
check( 0 === $child_status, 'the helper-missing child must run: ' . implode( '', $output ) );
check( is_array( $decoded ), 'the helper-missing child must answer JSON: ' . implode( '', $output ) );
check( array() === $decoded['equivalents'], 'a missing helper must have no equivalents' );
check( array( 'error' => '404' ) === $decoded['filter'], 'a missing helper must still fail the prefixed route' );

unset( $_SERVER['REQUEST_URI'] );
$GLOBALS['wp_query']->query_vars = array( 'iarf_cal_event' => 'annual-lecture' );
$document = iarf_cal_filter_seo_document( base_document() );
check( ! isset( $document['alternates'] ), 'a store that is not installed must print no alternates' );

/* ---------------------------------------------------------------- 2. accepted prefixed request */

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
$vars = iarf_cal_filter_prefixed_event_request(
	array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'another-event', 'p' => 999 )
);
check(
	array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' ) === $vars,
	'an accepted prefixed request must carry exactly the page and the stored slug'
);
check( false === iarf_cal_is_prefixed_event_not_found(), 'an accepted request is not a prefixed 404' );$GLOBALS['wp_query']->query_vars = $vars;
iarf_cal_handle_prefixed_event_request();
check( 'pl' === iarf_network_content_language(), 'template_redirect must publish the prefix language' );
check( array() === $GLOBALS['iarf_test_redirects'], 'an accepted canonical page must not redirect' );
check( array() === $GLOBALS['iarf_test_status'], 'an accepted page must not set a status' );

// The query string cannot swap the rendered event.
$_GET = array( 'iarf_cal_event' => 'members-only', 'page_id' => 999 );
check(
	array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ),
	'a query string must not swap the rendered event'
);

// The resolved event carries the translation, the prefixed URL and its text language.
$event = iarf_cal_get_current_event_for_seo();
check( is_object( $event ), 'an accepted prefixed request must resolve its event' );
check( 'Wykład roczny' === $event->title, 'the prefixed page must use the translated title' );
check( "<p>Treść wykładu</p>\n" === $event->description, 'the prefixed page must show the translated description through the display projection' );
check( $prefixed_main === $event->event_url, 'the prefixed page must carry the prefixed event URL' );
check( 'pl' === $event->text_language, 'the prefixed page must record the page text language' );

/* ---------------------------------------------------------------- 3. stale source */

reset_request();
check( array() === iarf_cal_event_equivalents( $edited ), 'an edited source must have no equivalent' );
$_SERVER['REQUEST_URI'] = '/pl/events/event/edited-event/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'a stale translation must fail the prefixed route' );
$_SERVER['REQUEST_URI'] = '/events/event/edited-event/';
$GLOBALS['wp_query']->query_vars = array( 'iarf_cal_event' => 'edited-event' );
$document = iarf_cal_filter_seo_document( base_document() );
check( ! isset( $document['alternates'] ), 'a stale source must print no alternates' );

/* ---------------------------------------------------------------- 4. exclusions */

$exclusions = array(
	'allowed users'            => array( 6, 'members-only' ),
	'working group'            => array( 7, 'group-retreat' ),
	'session row'              => array( 8, 'workshop-session' ),
	'pending status'           => array( 9, 'draft-lecture' ),
	'LMS source'               => array( 10, 'lms-lecture' ),
	'meeting source'           => array( 11, 'meeting-event' ),
	'empty slug'               => array( 12, '' ),
	'source language itself'   => array( 13, 'polish-event' ),
);
foreach ( $exclusions as $label => $fixture ) {
	reset_request();
	check( array() === iarf_cal_event_equivalents( iarf_test_event_object( $fixture[0] ) ), 'an event excluded by ' . $label . ' must have no equivalent' );
	if ( '' !== $fixture[1] ) {
		$_SERVER['REQUEST_URI'] = '/pl/events/event/' . $fixture[1] . '/';
		check(
			array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ),
			'a prefixed page for an event excluded by ' . $label . ' must be a 404'
		);
	}
}

// A published German translation while the launch set is Polish only.
reset_request();
$GLOBALS['iarf_test_options']['iarf_network_public_content_languages'] = array( 'pl' );
check( array() === iarf_cal_event_equivalents( $german ), 'a language outside the launch set must not be an equivalent' );
$_SERVER['REQUEST_URI'] = '/de/events/event/german-event/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'a prefix outside the launch set must be a 404' );

// No default page: no route, no equivalents, no 404 injection.
reset_request();
$GLOBALS['iarf_test_options']['iarf_cal_default_page'] = 0;
check( null === iarf_cal_prefixed_event_request(), 'without a calendar page there is no prefixed route' );
check( array() === iarf_cal_event_equivalents( $main ), 'without a calendar page there are no equivalents' );
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
check( array( 'page_id' => 1 ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => 1 ) ), 'without a calendar page the request filter must stay untouched' );
$provider = new IARF_Cal_Sitemap_Provider();
check( array() === $provider->get_url_list( 1, 'event-translations' ), 'without a calendar page the translation sitemap must be empty' );
check( 0 === $provider->get_max_num_pages( 'event-translations' ), 'without a calendar page the translation sitemap must have no pages' );

// An unpublished calendar page is the same as none.
reset_request();
$GLOBALS['iarf_test_pages'][ IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ]->post_status = 'draft';
check( array() === iarf_cal_event_equivalents( $main ), 'an unpublished calendar page must not offer equivalents' );
$GLOBALS['iarf_test_pages'][ IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ]->post_status = 'publish';

/* ---------------------------------------------------------------- 5. series */

reset_request();
check(
	array( 'pl' => home_url( '/pl/events/event/series-lecture-1/' ) ) === iarf_cal_event_equivalents( iarf_test_event_object( 20 ) ),
	'an occurrence whose own text matches the series translation must have an equivalent'
);
check(
	array( 'pl' => home_url( '/pl/events/event/series-lecture-2/' ) ) === iarf_cal_event_equivalents( iarf_test_event_object( 21 ) ),
	'a later matching occurrence must have its own equivalent'
);
check(
	array() === iarf_cal_event_equivalents( iarf_test_event_object( 22 ) ),
	'an occurrence whose own text diverged must have no equivalent'
);

/* ---------------------------------------------------------------- 5b. batch resolution */

reset_request();
$batch = iarf_cal_event_equivalents_for_rows(
	array(
		iarf_test_event_object( 5 ),
		iarf_test_event_object( 20 ),
		iarf_test_event_object( 22 ),
		iarf_test_event_object( 6 ),
	)
);
check( array( 'pl' => $prefixed_main ) === $batch[5], 'the batch resolver must answer for a single event' );
check( array( 'pl' => home_url( '/pl/events/event/series-lecture-1/' ) ) === $batch[20], 'the batch resolver must answer for a series occurrence' );
check( array() === $batch[22], 'the batch resolver must exclude a diverged occurrence' );
check( array() === $batch[6], 'the batch resolver must exclude a restricted event' );
check( 'Wykład roczny' === ( iarf_cal_event_translation( iarf_test_event_object( 5 ), 'pl' )['title'] ?? '' ), 'the published text must be readable by language' );
check( null === iarf_cal_event_translation( iarf_test_event_object( 22 ), 'pl' ), 'a diverged occurrence must expose no text' );
check( null === iarf_cal_event_translation( iarf_test_event_object( 5 ), 'de' ), 'a language without a translation must expose no text' );

// An unknown or excluded slug on the prefixed path is a real 404.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/no-such-event/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'an unknown prefixed slug must be a 404' );
iarf_cal_handle_prefixed_event_request();
check( null === iarf_network_content_language(), 'a prefixed 404 must not publish a content language' );
check( array() === $GLOBALS['iarf_test_redirects'], 'a prefixed 404 must not redirect' );

/* ---------------------------------------------------------------- 6. slug redirect */
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/Annual-Lecture/?ref=x&lang=de';
$_GET = array( 'ref' => 'x', 'lang' => 'de' );
try {
	iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) );
	iarf_cal_handle_prefixed_event_request();
	check( false, 'a non-canonical prefixed slug must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 301 === $redirect->status, 'the slug redirect must be permanent' );
	check( $prefixed_main . '?ref=x' === $redirect->location, 'the slug redirect must keep ref and drop lang, actually ' . $redirect->location );
}

// The canonical prefixed URL is served, never redirected again.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) );
iarf_cal_handle_prefixed_event_request();
check( array() === $GLOBALS['iarf_test_redirects'], 'the canonical prefixed URL must not redirect to itself' );
check( 'pl' === iarf_network_content_language(), 'the canonical prefixed URL must be accepted' );

/* ---------------------------------------------------------------- 6b. prefixed calendar listing */

// The calendar page has no served translations, so a prefixed listing goes to
// the English page instead of a 404. Prefixed event pages keep their handler.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/';
try {
	iarf_cal_redirect_prefixed_calendar_page();
	check( false, 'a prefixed calendar listing must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 302 === $redirect->status, 'the calendar listing redirect must be temporary' );
	check( home_url( '/events/' ) === $redirect->location, 'the calendar listing must target the calendar page, actually ' . $redirect->location );
}

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/?view=list&lang=pl';
$_GET = array( 'view' => 'list', 'lang' => 'pl' );
try {
	iarf_cal_redirect_prefixed_calendar_page();
	check( false, 'a prefixed listing with a query must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( home_url( '/events/' ) . '?view=list' === $redirect->location, 'the listing must keep view and drop lang, actually ' . $redirect->location );
}

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events';
try {
	iarf_cal_redirect_prefixed_calendar_page();
	check( false, 'a prefixed listing without a trailing slash must redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( home_url( '/events/' ) === $redirect->location, 'the slashless listing must target the calendar page, actually ' . $redirect->location );
}

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/some-slug/';
iarf_cal_redirect_prefixed_calendar_page();
check( array() === $GLOBALS['iarf_test_redirects'], 'a prefixed event page must not use the calendar listing redirect' );

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/eventsx/';
iarf_cal_redirect_prefixed_calendar_page();
check( array() === $GLOBALS['iarf_test_redirects'], 'a path that only shares the calendar prefix must not redirect' );

reset_request();
$_SERVER['REQUEST_URI'] = '/events/';
iarf_cal_redirect_prefixed_calendar_page();
check( array() === $GLOBALS['iarf_test_redirects'], 'the unprefixed calendar page must not redirect' );

/* ---------------------------------------------------------------- 7. SEO */

reset_request();
$_SERVER['REQUEST_URI'] = '/events/event/annual-lecture/';
// The bare route is a rewrite rule, so WordPress sets the query var.
$GLOBALS['wp_query']->query_vars = array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' );
$document = iarf_cal_filter_seo_document( base_document() );
check( $bare_main === $document['canonical'], 'the bare canonical must be the bare URL' );
check( false === $document['robots']['noindex'], 'the bare page must be indexable' );
check(
	array( 'en', 'pl', 'x-default' ) === array_keys( $document['alternates'] ),
	'the bare page must list the source, the equivalent and x-default: ' . implode( ',', array_keys( (array) ( $document['alternates'] ?? array() ) ) )
);
check( $bare_main === $document['alternates']['en'], 'the source alternate must be the bare URL' );
check( $prefixed_main === $document['alternates']['pl'], 'the equivalent alternate must be prefixed' );
check( 'en_GB' === $document['og_locale'], 'the bare page must use the source Open Graph locale' );
check( ! isset( $document['og_locale_alternates'] ), 'the bare page must not list locale alternates' );
check( 'en' === schema_node( $document, 'WebPage' )['inLanguage'], 'the bare WebPage inLanguage must be the source language' );
check( 'Annual lecture' === $document['title'], 'the bare page must keep the source title' );
check( ! isset( schema_node( $document, 'Event' )['inLanguage'] ), 'the Event node must not claim a spoken language' );

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
$GLOBALS['wp_query']->query_vars = iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) );
iarf_cal_handle_prefixed_event_request();
$document = iarf_cal_filter_seo_document( base_document() );
check( $prefixed_main === $document['canonical'], 'the prefixed canonical must be the equivalent' );
check( false === $document['robots']['noindex'], 'the prefixed page must stay indexable' );
check( 'Wykład roczny' === $document['title'], 'the prefixed title must be translated' );
check( 'Treść wykładu' === $document['description'], 'the prefixed description must be translated' );
check( 'pl_PL' === $document['og_locale'], 'the prefixed page must use the page language locale' );
check( in_array( 'en_GB', (array) $document['og_locale_alternates'], true ), 'the prefixed page must list the source locale' );
check( 'pl' === schema_node( $document, 'WebPage' )['inLanguage'], 'the prefixed WebPage inLanguage must be the page language' );
check( $prefixed_main === schema_node( $document, 'Event' )['url'], 'the Event url must be prefixed' );
check( $prefixed_main . '#event' === schema_node( $document, 'Event' )['@id'], 'the Event @id must be prefixed' );
check( $prefixed_main . '#webpage' === schema_node( $document, 'Event' )['mainEntityOfPage']['@id'], 'the Event mainEntityOfPage must be prefixed' );
check( 'Wykład roczny' === schema_node( $document, 'Event' )['name'], 'the Event name must be translated' );
check( $prefixed_main === $document['schema'][ array_key_last( $document['schema'] ) ]['itemListElement'][2]['item'], 'the breadcrumb must use the canonical' );

// A session row stays out of the index, prefixed or not.
reset_request();
$_SERVER['REQUEST_URI'] = '/events/event/workshop-session/';
$GLOBALS['wp_query']->query_vars = array( 'iarf_cal_event' => 'workshop-session' );
$document = iarf_cal_filter_seo_document( base_document() );
check( true === $document['robots']['noindex'], 'a session page must stay noindex' );
check( ! isset( $document['alternates'] ), 'a session page must print no alternates' );

// Standalone head: one canonical, printed through render_head.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
$GLOBALS['wp_query']->query_vars = iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) );
iarf_cal_handle_prefixed_event_request();
$head = run_wp_head();
check( 1 === substr_count( $head, 'rel="canonical"' ), 'the standalone head must print exactly one canonical' );
check( false !== strpos( $head, 'href="' . $prefixed_main . '"' ), 'the standalone canonical must be prefixed' );
check( false !== strpos( $head, '"inLanguage":"pl"' ), 'the standalone JSON-LD must carry the page language' );
check( false === strpos( $head, '<title>' ), 'render_head must never print a title' );

// One JSON-LD graph per event page: the standalone head prints it, nothing else does.
check( 1 === substr_count( $head, 'application/ld+json' ), 'the event page must print exactly one JSON-LD graph' );

/* ---------------------------------------------------------------- 7b. display wiring */

$display_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-display.php' );
check(
	(bool) preg_match( '/\$event_slug = get_query_var\(\x27iarf_cal_event\x27\);.*?iarf_cal_get_current_event_for_seo\(\).*?render_individual_event\(\$resolved\)/s', $display_source ),
	'the detail renderer must reuse the resolved event for the event query var'
);

/* ---------------------------------------------------------------- 8. theme language list */
reset_request();
$_SERVER['REQUEST_URI'] = '/events/event/annual-lecture/';
$GLOBALS['wp_query']->query_vars = array( 'iarf_cal_event' => 'annual-lecture' );
$versions = iarf_cal_filter_language_versions( array( 'sentinel' ) );
check( 2 === count( $versions ), 'the bare event must offer the source and the equivalent' );
check( 'en' === $versions[0]['hreflang'] && true === $versions[0]['current'], 'the bare page must mark the source current' );
check( 'pl' === $versions[1]['hreflang'] && false === $versions[1]['current'], 'the bare page must offer Polish as not current' );
check( $bare_main === $versions[0]['url'] && $prefixed_main === $versions[1]['url'], 'the language list must use the page URLs' );

reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
$_GET = array();
$GLOBALS['wp_query']->query_vars = iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) );
iarf_cal_handle_prefixed_event_request();
$versions = iarf_cal_filter_language_versions( array( 'sentinel' ) );
check( false === $versions[0]['current'] && true === $versions[1]['current'], 'the prefixed page must mark Polish current' );

reset_request();
$_SERVER['REQUEST_URI'] = '/events/event/members-only/';
$GLOBALS['wp_query']->query_vars = array( 'iarf_cal_event' => 'members-only' );
check( array() === iarf_cal_filter_language_versions( array( 'sentinel' ) ), 'an event without equivalents must offer no language list' );

reset_request();
check( array( 'sentinel' ) === iarf_cal_filter_language_versions( array( 'sentinel' ) ), 'a non-event request must pass the language list through' );

/* ---------------------------------------------------------------- 9. app URL mapping */

reset_request();
check(
	$prefixed_main . '#agenda' === iarf_cal_filter_app_equivalent_url( 'keep', $bare_main . '#agenda', 'pl-PL' ),
	'the adapter must map a bare event URL and keep the fragment'
);
check(
	'keep' === iarf_cal_filter_app_equivalent_url( 'keep', 'https://elsewhere.test/events/event/annual-lecture/', 'pl' ),
	'the adapter must ignore another host'
);
check(
	'keep' === iarf_cal_filter_app_equivalent_url( 'keep', home_url( '/events/event/no-such-event/' ), 'pl' ),
	'the adapter must ignore unknown slugs'
);
check(
	'keep' === iarf_cal_filter_app_equivalent_url( 'keep', home_url( '/events/event/members-only/' ), 'pl' ),
	'the adapter must ignore events without an equivalent'
);
check(
	'keep' === iarf_cal_filter_app_equivalent_url( 'keep', $bare_main, 'fr' ),
	'the adapter must ignore languages outside the launch set'
);
check(
	'keep' === iarf_cal_filter_app_equivalent_url( 'keep', $bare_main, 'de' ),
	'the adapter must ignore a launch language without an equivalent'
);

/* ---------------------------------------------------------------- 10. sitemap */

reset_request();
$provider = new IARF_Cal_Sitemap_Provider();
$subtypes = $provider->get_object_subtypes();
check( array_key_exists( 'event-translations', $subtypes ), 'a live launch set and store must list the translation subtype' );
check( array( '' => array( 'name' => 'calendar' ) ) !== $subtypes, 'the base subtype must keep its name' );
check( isset( $subtypes[''] ) && array( 'name' => 'calendar' ) === $subtypes[''], 'the base subtype must stay the calendar' );
$entries = $provider->get_url_list( 1, 'event-translations' );
$locs = array_column( $entries, 'loc' );
sort( $locs );
$expected = array(
	home_url( '/de/events/event/german-event/' ),
	home_url( '/pl/events/event/annual-lecture/' ),
	home_url( '/pl/events/event/exact-match/' ),
	home_url( '/pl/events/event/primary-match/' ),
	home_url( '/pl/events/event/series-lecture-1/' ),
	home_url( '/pl/events/event/series-lecture-2/' ),
);
sort( $expected );
check( $expected === $locs, 'the translation sitemap must hold exactly the current equivalents: ' . implode( ', ', $locs ) );
check( ! in_array( home_url( '/pl/events/event/series-lecture-3/' ), $locs, true ), 'a diverged occurrence must not reach the sitemap' );
check( ! in_array( home_url( '/pl/events/event/edited-event/' ), $locs, true ), 'a stale source must not reach the sitemap' );
check( 1 === $provider->get_max_num_pages( 'event-translations' ), 'one page of translation URLs is expected' );
$annual = array_values( array_filter( $entries, static fn( $entry ) => home_url( '/pl/events/event/annual-lecture/' ) === $entry['loc'] ) );
check( '2026-03-01 12:00:00' === ( $annual[0]['lastmod'] ?? '' ), 'the lastmod must be the later of the event and the translation' );

$base = $provider->get_url_list( 1, '' );
check( array( home_url( '/events/event/annual-lecture/' ), home_url( '/events/event/members-only/' ) ) === array_column( $base, 'loc' ), 'the base sitemap must keep today\'s output' );
check( 1 === $provider->get_max_num_pages( '' ), 'the base sitemap must keep its page count' );

// Dates of a recurring worship schedule stay out of the base sitemap and are
// noindex, once a worship category is configured; other events are unchanged.
$GLOBALS['iarf_test_db_log'] = array();
$GLOBALS['iarf_test_options']['iarf_cal_worship_category_id'] = 9;
$provider->get_url_list( 1, '' );
$provider->get_max_num_pages( '' );
$sitemap_sql = implode( "\n", $GLOBALS['iarf_test_db_log'] );
check( 2 === substr_count( $sitemap_sql, "AND NOT ( category_id = 9 AND COALESCE(recurrence_id, '') != '' )" ), 'both base sitemap queries must leave out recurring worship dates' );
$worship_date = (object) array( 'status' => 'approved', 'event_type' => 'single', 'category_id' => 9, 'recurrence_id' => 'rec-abc123' );
check( ! iarf_cal_event_is_publicly_indexable( $worship_date ), 'a recurring worship date must be noindex' );
check( iarf_cal_event_is_publicly_indexable( (object) array( 'status' => 'approved', 'event_type' => 'single', 'category_id' => 9, 'recurrence_id' => '' ) ), 'a one-off worship event stays indexable' );
check( iarf_cal_event_is_publicly_indexable( (object) array( 'status' => 'approved', 'event_type' => 'single', 'category_id' => 3, 'recurrence_id' => 'rec-abc123' ) ), 'a recurring event outside worship stays indexable' );
unset( $GLOBALS['iarf_test_options']['iarf_cal_worship_category_id'] );

// Off: no subtype, no entries.
reset_request();
$GLOBALS['iarf_test_options']['iarf_event_translations_enabled'] = false;
$provider = new IARF_Cal_Sitemap_Provider();
check( ! array_key_exists( 'event-translations', $provider->get_object_subtypes() ), 'a switched-off store must not list the translation subtype' );
check( array() === $provider->get_url_list( 1, 'event-translations' ), 'a switched-off store must produce no translation URLs' );
check( 0 === $provider->get_max_num_pages( 'event-translations' ), 'a switched-off store must report no translation pages' );

/* ---------------------------------------------------------------- 11. legacy slug redirect */

$legacy = extract_function( $calendar_source, 'iarf_cal_redirect_legacy_event_slug' );
check( '' !== $legacy, 'the legacy slug redirect must be found' );
eval( $legacy );
reset_request();
$GLOBALS['iarf_test_options']['iarf_cal_legacy_slug_redirects'] = array( 'annual-lecture' => 'annual-lecture-new' );
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
$GLOBALS['wp_query']->query_vars = array( 'iarf_cal_event' => 'annual-lecture' );
iarf_cal_redirect_legacy_event_slug();
check( array() === $GLOBALS['iarf_test_redirects'], 'a prefixed path must not use a legacy slug redirect' );

// Control: the same alias on the bare path still redirects.
$_SERVER['REQUEST_URI'] = '/events/event/annual-lecture/';
try {
	iarf_cal_redirect_legacy_event_slug();
	check( false, 'the bare legacy alias must still redirect' );
} catch ( Iarf_Test_Redirect $redirect ) {
	check( 301 === $redirect->status, 'the bare legacy alias must be permanent' );
	check( home_url( '/events/event/annual-lecture-new/' ) === $redirect->location, 'the bare legacy alias must target the new slug, actually ' . $redirect->location );
}

/* ---------------------------------------------------------------- 12. rewrite rule */

$rewrite = extract_function( $calendar_source, 'iarf_cal_add_rewrite_rules' );
$flush   = extract_function( $calendar_source, 'iarf_cal_maybe_flush_rewrite_rules' );
check( '' !== $rewrite && '' !== $flush, 'both rewrite functions must be found' );
eval( $rewrite );
eval( $flush );

reset_request();
iarf_cal_add_rewrite_rules();
$patterns = array_column( $GLOBALS['iarf_test_rewrite_rules'], 0 );
check( in_array( '^events/event/([^/]+)/?$', $patterns, true ), 'the bare event rule must stay' );
check( in_array( '^(de|hi|hu|ja|nl|pl)/events/event/([^/]+)/?$', $patterns, true ), 'the prefixed event rule must cover the six languages' );
$prefixed_rule = null;
foreach ( $GLOBALS['iarf_test_rewrite_rules'] as $rule ) {
	if ( '^(de|hi|hu|ja|nl|pl)/events/event/([^/]+)/?$' === $rule[0] ) {
		$prefixed_rule = $rule;
	}
}
check( null !== $prefixed_rule, 'the prefixed rule must be found' );
check(
	'index.php?page_id=' . IARF_CAL_EQUIVALENTS_FIXTURE_PAGE . '&iarf_cal_event=$matches[2]' === $prefixed_rule[1],
	'the prefixed rule must pass the pinned page and the second match'
);

// The flush signature must have changed, and it follows the page path.
$GLOBALS['iarf_test_options']['iarf_cal_rewrite_signature'] = md5( 'event|' . IARF_CAL_EQUIVALENTS_FIXTURE_PAGE . '|event-query-var-v1' );
$GLOBALS['iarf_test_rewrite_flushes'] = 0;
iarf_cal_maybe_flush_rewrite_rules();
check( 1 === $GLOBALS['iarf_test_rewrite_flushes'], 'the old signature must flush once' );
iarf_cal_maybe_flush_rewrite_rules();
check( 1 === $GLOBALS['iarf_test_rewrite_flushes'], 'the new signature must not flush again' );
$renamed_from = $GLOBALS['iarf_test_pages'][ IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ]->uri;
$GLOBALS['iarf_test_pages'][ IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ]->uri = 'whats-on';
iarf_cal_maybe_flush_rewrite_rules();
check( 2 === $GLOBALS['iarf_test_rewrite_flushes'], 'renaming the calendar page must flush once' );
iarf_cal_maybe_flush_rewrite_rules();
check( 2 === $GLOBALS['iarf_test_rewrite_flushes'], 'the renamed page must not flush again' );
$GLOBALS['iarf_test_pages'][ IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ]->uri = $renamed_from;

// Without the helper the prefixed rule must not be registered at all.
$child = 'function add_rewrite_rule($pattern, $target, $position = "bottom") { $GLOBALS["rules"][] = array($pattern, $target, $position); }'
	. 'function get_option($name, $default = false) { return "iarf_cal_default_page" === $name ? 77 : ("iarf_cal_event_url_base" === $name ? "event" : $default); }'
	. 'function get_page_uri($id) { return "events"; }'
	. $rewrite
	. 'iarf_cal_add_rewrite_rules();'
	. 'echo json_encode(array_column($GLOBALS["rules"], 0));';
$output = array();
exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $child ) . ' 2>&1', $output, $child_status );
$patterns = json_decode( implode( '', $output ), true );
check( 0 === $child_status && is_array( $patterns ), 'the rewrite child must run: ' . implode( '', $output ) );
check(
	! in_array( '^(de|hi|hu|ja|nl|pl)/events/event/([^/]+)/?$', $patterns, true ),
	'without the helper no prefixed rule may be registered: ' . implode( '', $output )
);
check( in_array( '^events/event/([^/]+)/?$', $patterns, true ), 'without the helper the bare rule must stay' );

/* ---------------------------------------------------------------- 13. service reads */

reset_request();
$service = new IARF_Event_Translation_Service();
$rows = array( $main, $primary_match, $exact_match );
$published = $service->published_for_rows( $rows, array( 'pl' ) );
check( isset( $published[5]['pl'] ) && 'Wykład roczny' === $published[5]['pl']['title'], 'an exact target must win' );
check( 1 === $published[5]['pl']['published_revision'], 'the published revision must be reported' );
check( '2026-03-01 12:00:00' === $published[5]['pl']['published_at'], 'the publication time must be reported' );
check( isset( $published[23]['pl'] ), 'a single regional target must match by primary subtag' );
check( 'Dopasowanie główne' === $published[23]['pl']['title'], 'the primary-subtag match must use that target' );
check( isset( $published[24]['pl'] ) && 'Dokładne dopasowanie' === $published[24]['pl']['title'], 'an exact target must beat a regional one' );
check( ! isset( $published[5]['de'] ), 'a language without a publication must be absent' );

// A region-qualified request still matches the plain target.
$published = $service->published_for_rows( array( $main ), array( 'pl-PL' ) );
check( isset( $published[5]['pl'] ), 'a region-qualified language must match the primary target' );

// The source language is never its own equivalent.
$published = $service->published_for_rows( array( $polish ), array( 'pl' ) );
check( array() === $published, 'the source language must never be an equivalent' );

// A database error reads as "no translations" and never throws.
reset_request();
$GLOBALS['iarf_test_db_error'] = true;
$service = new IARF_Event_Translation_Service();
check( array() === $service->published_for_rows( array( $main ), array( 'pl' ) ), 'a database error must return no translations' );
check( array() === $service->published_keys( array( 'pl' ) ), 'a database error must return no keys' );
$GLOBALS['iarf_test_db_error'] = false;

// Unpublished rows are not keys.
reset_request();
$GLOBALS['iarf_test_translations']['event:30|pl'] = array(
	'source_kind'        => 'cal_event',
	'source_key'         => 'event:30',
	'target_language'    => 'pl',
	'working_revision'   => 1,
	'published_revision' => 0,
	'state_json'         => (string) json_encode(
		array(
			'working'   => array( 'title' => 'Wersja robocza', 'html' => '<p>Treść</p>', 'status' => 'in_review' ),
			'published' => null,
			'receipts'  => array(),
		)
	),
	'updated_at'         => '2026-03-02 12:00:00',
);
$keys = $service->published_keys( array( 'pl' ) );
sort( $keys );
check( in_array( 'event:5', $keys, true ), 'a published key must be listed' );
check( in_array( 'series:rec-1', $keys, true ), 'a published series key must be listed' );
check( ! in_array( 'event:30', $keys, true ), 'an unpublished row must not be a key' );
check( ! in_array( 'event:14', $keys, true ), 'a key published only in another language must not be listed' );

/* ---------------------------------------------------------------- 14. review fixes */

// A failed stored read fails closed instead of hashing whatever was passed in.
reset_request();
$GLOBALS['iarf_test_db_error_on'] = 'FROM `wp_iarf_cal_events`';
check( array() === iarf_cal_event_equivalents( iarf_test_event_object( 5 ) ), 'an unreadable stored row must have no equivalent' );
check( null === iarf_cal_raw_event_row( iarf_test_event_object( 5 ) ), 'an unreadable stored row must never fall back to the supplied row' );

// Switched off: a bare page reads no event row and no language registry.
reset_request();
$GLOBALS['iarf_test_options']['iarf_event_translations_enabled'] = false;
$_SERVER['REQUEST_URI'] = '/events/event/annual-lecture/';
$GLOBALS['wp_query']->query_vars = array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' );
$before = count( $GLOBALS['iarf_test_db_log'] );
$document = iarf_cal_filter_seo_document( base_document() );
check( 'en' === schema_node( $document, 'WebPage' )['inLanguage'], 'a switched-off bare page must still name its language' );
check( array() === iarf_cal_filter_language_versions( array( 'sentinel' ) ), 'a switched-off bare page must offer no language list' );
check_db_queries_after( $before, 'a switched-off bare page must not query the database' );
check( ! isset( $GLOBALS['iarf_network_public_content_languages_cache'] ), 'a switched-off store must be checked before the launch set' );

// A path without a prefix never builds the calendar route.
reset_request();
$_SERVER['REQUEST_URI'] = '/wp-json/iarf/v1/me';
check( array( 'rest_route' => '/iarf/v1/me' ) === iarf_cal_filter_prefixed_event_request( array( 'rest_route' => '/iarf/v1/me' ) ), 'an unprefixed request must pass through' );
check( ! array_key_exists( 'iarf_cal_prefixed_event_route', $GLOBALS ), 'an unprefixed request must not read the calendar route' );

// WordPress also matches the decoded path, so encoded prefixes reach the
// prefixed rule without being the prefixed route; they are 404s, on or off.
$prefixed_event_rule = '^(de|hi|hu|ja|nl|pl)/events/event/([^/]+)/?$';
$prefixed_event_query = 'page_id=' . IARF_CAL_EQUIVALENTS_FIXTURE_PAGE . '&iarf_cal_event=annual-lecture';
foreach ( array( true, false ) as $enabled ) {
	foreach ( array( '/p%6C/events/event/annual-lecture/', '/pl/%65vents/event/annual-lecture/', '/index.php/pl/events/event/annual-lecture/' ) as $uri ) {
		reset_request();
		$GLOBALS['iarf_test_options']['iarf_event_translations_enabled'] = $enabled;
		$_SERVER['REQUEST_URI'] = $uri;
		$GLOBALS['wp'] = (object) array( 'matched_rule' => $prefixed_event_rule, 'matched_query' => $prefixed_event_query );
		check(
			array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' ) ),
			'an encoded prefixed path must be a 404: ' . $uri . ( $enabled ? ' (on)' : ' (off)' )
		);
		check( iarf_network_is_prefixed_not_found(), 'an encoded prefixed event path must veto the app shells: ' . $uri );
	}
}
reset_request();
$_SERVER['REQUEST_URI'] = '/events/event/annual-lecture/';
$GLOBALS['wp'] = (object) array( 'matched_rule' => '^events/event/([^/]+)/?$', 'matched_query' => $prefixed_event_query );
$bare_vars = array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'annual-lecture' );
check( $bare_vars === iarf_cal_filter_prefixed_event_request( $bare_vars ), 'the bare rule must pass through untouched' );
check( ! iarf_cal_is_prefixed_event_not_found(), 'the bare rule is not a prefixed 404' );
check( $prefixed_event_rule === iarf_cal_prefixed_event_rule( 'events', 'event' ), 'the registered rule and the request check must share one builder' );

// A renamed calendar page leaves the old stored rule until the next flush;
// what it matches is a 404 too, raw or encoded, never a source-language page.
foreach ( array( '/pl/old-events/event/annual-lecture/', '/p%6C/old-events/event/annual-lecture/' ) as $uri ) {
	reset_request();
	$_SERVER['REQUEST_URI'] = $uri;
	$GLOBALS['wp'] = (object) array( 'matched_rule' => '^(de|hi|hu|ja|nl|pl)/old\\-events/event/([^/]+)/?$', 'matched_query' => $prefixed_event_query );
	check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( $bare_vars ), 'a stale prefixed event rule must be a 404: ' . $uri );
}
// The course rule shares the prefix but is not an event rule.
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/network/courses/test-course/';
$GLOBALS['wp'] = (object) array( 'matched_rule' => '^(de|hi|hu|ja|nl|pl)/network/courses/([^/]+)/?$', 'matched_query' => 'iarf_network_app=1&iarf_network_content_language=pl&iarf_network_course_slug=test-course' );
check( ! iarf_cal_is_prefixed_event_not_found(), 'the course rule is not a prefixed event 404' );

// An encoded prefixed 404 is not redirected to a bare legacy slug either.
reset_request();
$GLOBALS['iarf_test_options']['iarf_cal_legacy_slug_redirects'] = array( 'annual-lecture' => 'annual-lecture-new' );
$_SERVER['REQUEST_URI'] = '/p%6C/events/event/annual-lecture/';
$GLOBALS['wp'] = (object) array( 'matched_rule' => $prefixed_event_rule, 'matched_query' => $prefixed_event_query );
$GLOBALS['wp_query']->query_vars = iarf_cal_filter_prefixed_event_request( $bare_vars );
iarf_cal_redirect_legacy_event_slug();
check( array() === $GLOBALS['iarf_test_redirects'], 'an encoded prefixed 404 must not use a legacy slug redirect' );

// The register shell cannot reclaim a prefixed event 404.
foreach ( array( '/pl/events/event/register-day/', '/pl/events/event/no-such-event/?x=/register' ) as $uri ) {
	reset_request();
	$_SERVER['REQUEST_URI'] = $uri;
	check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array() ), 'a missing prefixed event must be a 404: ' . $uri );
	check( iarf_network_is_prefixed_not_found(), 'a prefixed event 404 must count as a prefixed 404: ' . $uri );
	check( false === iarf_network_request_is_register_shell(), 'a prefixed event 404 must not become the register shell: ' . $uri );
}
reset_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/annual-lecture/';
check( ! iarf_network_is_prefixed_not_found(), 'an accepted prefixed event is not a prefixed 404' );

/* ---------------------------------------------------------------- 15. LMS-published events */

// An event the LMS publishes for one course session has an equivalent in L
// when the LMS switch is on, its course is served in L (the course rule, whose
// per-request answer is seeded here; tests/course_equivalents_test.php covers
// the rule itself), the event still carries the published text, and the
// snapshot holds a complete, published L localisation of the session.
$GLOBALS['iarf_test_lms_courses'] = array(
	401 => array( 'id' => 401, 'title' => 'Peace course', 'source_language' => 'en', 'status' => 'published', 'published_revision_id' => 9 ),
	402 => array( 'id' => 402, 'title' => 'Other course', 'source_language' => 'en', 'status' => 'published', 'published_revision_id' => 10 ),
	403 => array( 'id' => 403, 'title' => 'Kurs polski', 'source_language' => 'pl', 'status' => 'published', 'published_revision_id' => 11 ),
);
$lms_localization = static function ( string $type, int $id, string $language, string $title, string $description = '', array $extra = array() ): array {
	return array_merge( array( 'entity_type' => $type, 'entity_id' => $id, 'language' => $language, 'title' => $title, 'description' => $description, 'status' => 'published', 'is_stale' => false ), $extra );
};
$GLOBALS['iarf_test_lms_snapshots'] = array(
	401 => array(
		'course'        => array( 'title' => 'Peace course', 'source_language' => 'en' ),
		'syllabus'      => array(
			array( 'id' => 4011, 'parent_id' => 0, 'title' => 'Opening', 'description' => '<p>Welcome</p>' ),
			array( 'id' => 4012, 'parent_id' => 0, 'title' => 'Repeated', 'description' => '<p>Twice</p>' ),
			array( 'id' => 4013, 'parent_id' => 4012, 'title' => 'Morning', 'description' => '' ),
			array( 'id' => 4014, 'parent_id' => 0, 'title' => 'Closing', 'description' => '<p>Goodbye</p>' ),
		),
		'localizations' => array(
			$lms_localization( 'course', 401, 'pl', 'Kurs pokoju' ),
			$lms_localization( 'syllabus', 4011, 'pl', 'Otwarcie', '<p>Witamy</p>' ),
			// The source session has a description, its translation does not.
			$lms_localization( 'syllabus', 4012, 'pl', 'Powtórka' ),
			// Flagged stale, or not published: neither counts.
			$lms_localization( 'syllabus', 4014, 'pl', 'Zamknięcie', '<p>Do widzenia</p>', array( 'is_stale' => true ) ),
			$lms_localization( 'syllabus', 4011, 'de', 'Eröffnung', '<p>Willkommen</p>', array( 'status' => 'approved' ) ),
		),
	),
	402 => array(
		'course'        => array( 'title' => 'Other course', 'source_language' => 'en' ),
		'syllabus'      => array( array( 'id' => 4021, 'parent_id' => 0, 'title' => 'Only', 'description' => '<p>One</p>' ) ),
		'localizations' => array( $lms_localization( 'syllabus', 4021, 'pl', 'Jedyna', '<p>Jedna</p>' ) ),
	),
	403 => array(
		'course'        => array( 'title' => 'Kurs polski', 'source_language' => 'pl' ),
		'syllabus'      => array( array( 'id' => 4031, 'parent_id' => 0, 'title' => 'Spotkanie', 'description' => '<p>Opis</p>' ) ),
		'localizations' => array( $lms_localization( 'syllabus', 4031, 'pl', 'Spotkanie', '<p>Opis</p>' ) ),
	),
);
$GLOBALS['iarf_test_lms_published_at'] = '2026-03-05 09:00:00';
$lms_event = static function ( int $id, string $slug, int $course, int $session, string $title, array $extra = array() ): array {
	return seed_event( $id, $slug, array_merge( array( 'source_type' => 'iarf_lms', 'source_id' => $course, 'source_sub_id' => $session, 'title' => $title, 'description' => '<p>English</p>' ), $extra ) );
};
$lms_opening  = $lms_event( 40, 'peace-opening', 401, 4011, 'Peace course: Opening' );
$lms_repeated = $lms_event( 41, 'peace-repeated', 401, 4012, 'Peace course: Repeated', array( 'event_type' => 'parent' ) );
$lms_session  = $lms_event( 42, 'peace-repeated-morning', 401, 4013, 'Peace course: Repeated', array( 'event_type' => 'session', 'parent_id' => 41 ) );
$lms_drifted  = $lms_event( 43, 'peace-opening-old', 401, 4011, 'Peace course: Opening (old)' );
$lms_closing  = $lms_event( 44, 'peace-closing', 401, 4014, 'Peace course: Closing' );
$lms_other    = $lms_event( 45, 'other-only', 402, 4021, 'Other course' );
$lms_polish   = $lms_event( 46, 'kurs-polski', 403, 4031, 'Kurs polski' );
$lms_meeting  = seed_event( 47, 'lms-like-meeting', array( 'source_type' => 'iarf_meeting', 'source_id' => 401, 'source_sub_id' => 4011, 'title' => 'Peace course: Opening' ) );
$prefixed_opening = home_url( '/pl/events/event/peace-opening/' );

/** Reset, switch the LMS source on and seed the course rule's answers. */
$lms_request = static function ( bool $lms_on = true, bool $store_on = true ): void {
	reset_request();
	$GLOBALS['iarf_test_options']['iarf_cal_lms_event_equivalents_enabled'] = $lms_on;
	$GLOBALS['iarf_test_options']['iarf_event_translations_enabled']         = $store_on;
	$GLOBALS['iarf_network_equivalents_cache'] = array(
		401 => array( 'pl' => home_url( '/pl/network/courses/peace-course/' ) ),
		402 => array(),
		// The course rule never serves a course in its own language; a stray
		// answer must still not make the source language an equivalent.
		403 => array( 'pl' => home_url( '/pl/network/courses/kurs-polski/' ) ),
	);
};

// Off by default: the existing LMS row and the new ones have no equivalent.
reset_request();
check( array() === iarf_cal_event_equivalents( $lms_opening ), 'the LMS switch must be off by default' );
check( array() === $GLOBALS['iarf_test_lms_snapshot_reads'], 'a switched-off LMS source must read no snapshot' );

$lms_request();
check( array( 'pl' => $prefixed_opening ) === iarf_cal_event_equivalents( $lms_opening ), 'a served course with a complete session translation must give its event an equivalent' );
$text = iarf_cal_event_translation( $lms_opening, 'pl' );
check( 'Kurs pokoju: Otwarcie' === ( $text['title'] ?? '' ), 'the title must be composed from the localised course and session titles: ' . ( $text['title'] ?? '' ) );
check( '<p>Witamy</p>' === ( $text['html'] ?? '' ), 'the description must be the localised session description' );
check( '2026-03-05 09:00:00' === iarf_cal_event_translation_published_at( $lms_opening, 'pl' ), 'the publication time must be the course revision\'s' );

$lms_request();
$batch = iarf_cal_event_equivalents_for_rows( array( $lms_opening, $lms_repeated, $lms_session, $lms_drifted, $lms_closing, $lms_other, $lms_polish, $lms_meeting, $main ) );
check( array( 'pl' => $prefixed_opening ) === $batch[40], 'the batch must answer for the LMS event' );
check( array() === $batch[41], 'a session translation without the description its source has must not count' );
check( array() === $batch[42], 'session rows must stay out' );
check( array() === $batch[43], 'an event that no longer carries the published text must have no equivalent' );
check( array() === $batch[44], 'a stale session translation must not count' );
check( array() === $batch[45], 'a course without an equivalent in L must not lend its events one' );
check( array() === $batch[46], 'the course\'s source language must never be an equivalent' );
check( array() === $batch[47], 'meeting-sourced rows must stay out' );
check( array( 'pl' => $prefixed_main ) === $batch[5], 'manual events must resolve beside LMS events' );
check( null === iarf_cal_event_translation( $lms_opening, 'de' ), 'an unpublished translation must expose no text' );
$reads = $GLOBALS['iarf_test_lms_snapshot_reads'];
sort( $reads );
check( array( 401, 403 ) === $reads, 'each served course snapshot is read once per request, and an unserved course\'s never: ' . implode( ',', $reads ) );

// The LMS source does not depend on the translation store.
$lms_request( true, false );
check( array( 'pl' => $prefixed_opening ) === iarf_cal_event_equivalents( $lms_opening ), 'LMS equivalents must not need the translation store' );
check( array() === iarf_cal_event_equivalents( $main ), 'manual events still need the store' );
$lms_request( false, true );
check( array() === iarf_cal_event_equivalents( $lms_opening ), 'the LMS switch off must remove LMS equivalents' );

// The prefixed page swaps the title and description; the bare page keeps them.
$lms_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/peace-opening/';
$GLOBALS['wp_query']->query_vars = iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) );
iarf_cal_handle_prefixed_event_request();
check( 'pl' === iarf_network_content_language(), 'the prefixed LMS event page must be accepted' );
$event = iarf_cal_get_current_event_for_seo();
check( is_object( $event ) && 'Kurs pokoju: Otwarcie' === $event->title, 'the prefixed LMS event page must show the localised title' );
check( "<p>Witamy</p>\n" === $event->description, 'the prefixed LMS event page must show the localised description' );
$document = iarf_cal_filter_seo_document( base_document() );
check( $prefixed_opening === $document['canonical'], 'the prefixed LMS event canonical must be prefixed' );
check( 'Kurs pokoju: Otwarcie' === schema_node( $document, 'Event' )['name'], 'the prefixed LMS Event name must be localised' );

$lms_request();
$_SERVER['REQUEST_URI'] = '/pl/events/event/peace-repeated/';
check( array( 'error' => '404' ) === iarf_cal_filter_prefixed_event_request( array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE ) ), 'an LMS event without an equivalent must be a prefixed 404' );

$lms_request();
$_SERVER['REQUEST_URI'] = '/events/event/peace-opening/';
$GLOBALS['wp_query']->query_vars = array( 'page_id' => IARF_CAL_EQUIVALENTS_FIXTURE_PAGE, 'iarf_cal_event' => 'peace-opening' );
$document = iarf_cal_filter_seo_document( base_document() );
check( array( 'en', 'pl', 'x-default' ) === array_keys( (array) ( $document['alternates'] ?? array() ) ), 'the bare LMS event page must list its hreflang alternates' );
check( $prefixed_opening === $document['alternates']['pl'], 'the bare LMS event page must point its Polish alternate at the prefixed page' );
check( 'Peace course: Opening' === $document['title'], 'the bare LMS event page must keep the English title' );

// The sitemap lists an LMS equivalent only while it is served.
$lms_request( true, false );
$provider = new IARF_Cal_Sitemap_Provider();
check( array_key_exists( 'event-translations', $provider->get_object_subtypes() ), 'the LMS switch alone must offer the translation sitemap' );
$locations = array_column( $provider->get_url_list( 1, 'event-translations' ), 'loc' );
check( array( $prefixed_opening ) === $locations, 'the sitemap must list exactly the served LMS equivalents: ' . implode( ', ', $locations ) );
$lms_request( true, false );
$entries = $provider->get_url_list( 1, 'event-translations' );
check( '2026-03-05 09:00:00' === ( $entries[0]['lastmod'] ?? '' ), 'the LMS sitemap lastmod must be the later of the event and course publication times' );
$lms_request( false, false );
check( ! array_key_exists( 'event-translations', $provider->get_object_subtypes() ), 'with both sources off there must be no translation sitemap' );
$lms_request( true, true );
$locations = array_column( $provider->get_url_list( 1, 'event-translations' ), 'loc' );
check( in_array( $prefixed_opening, $locations, true ) && in_array( $prefixed_main, $locations, true ), 'the sitemap must list manual and LMS equivalents together' );

/* ---------------------------------------------------------------- done */

echo "Event equivalents test passed.\n";
