<?php

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    private $code;
    private $message;
    public function __construct( $code = '', $message = '' ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function maybe_unserialize( $value ) {
    if ( ! is_string( $value ) ) return $value;
    $unserialized = @unserialize( $value, [ 'allowed_classes' => false ] );
    return false !== $unserialized || 'b:0;' === $value ? $unserialized : $value;
}
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function get_option( $name, $default = false ) { return $default; }
function get_bloginfo( $show = '' ) { return 'IARF Network'; }
// A site names its catalogue's default title through the filter; this test names the title its catalogue pages show.
function apply_filters( $hook, $value, ...$args ) { return 'iarf_network_default_catalogue_title' === $hook ? 'E-Learning Platform' : $value; }
function add_filter( $hook, $callback, $priority = 10 ) { return true; }
function add_action( $hook, $callback, $priority = 10 ) {
    if ( 'wp_head' === $hook ) $GLOBALS['wp_head_callbacks'][] = $callback;
    return true;
}
function is_404() { return false; }
function is_user_logged_in() { return ! empty( $GLOBALS['viewer_signed_in'] ); }
function get_query_var( $var ) { return 'iarf_network_app' === $var ? ( $GLOBALS['network_app_page'] ?? '' ) : ''; }
function iarf_network_equivalents_helper_ready(): bool { return true; }

/** Stands in for the theme-independent head renderer: it shows the title and whether the page is kept out of the index. */
final class IARF_Public_Equivalents_V1 {
    public static function render_head( array $document ): string {
        return '<title>' . $document['title'] . '</title>' . ( ! empty( $document['robots']['noindex'] ) ? '<meta name="robots" content="noindex">' : '' );
    }
}
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html_e( string $text, string $domain = '' ): void { echo htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_attr( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ): string { return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : ''; }
function home_url( string $path = '/' ): string { return 'https://network.test' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function untrailingslashit( string $value ): string { return rtrim( $value, '/' ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/' ) . '/'; }
function wp_strip_all_tags( string $value, bool $remove_breaks = false ): string { return strip_tags( $value ); }
function wp_html_excerpt( string $value, int $length, string $more = '' ): string { return strlen( $value ) > $length ? substr( $value, 0, $length ) . $more : $value; }

/** A database that holds the catalogue header and its introduction, as the options table stores them. */
final class Catalogue_Text_Test_Database {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $header = null;
    public $intro = null;

    public function prepare( $query, ...$args ) { return (string) $query; }

    public function get_results( $query, $output = ARRAY_A ) {
        if ( ! str_contains( (string) $query, 'option_name' ) ) return [];
        $rows = [];
        if ( $this->header !== null ) $rows[] = [ 'option_name' => 'iarf_lms_catalogue_header', 'option_value' => serialize( $this->header ) ];
        if ( $this->intro !== null ) $rows[] = [ 'option_name' => 'iarf_lms_intro_html', 'option_value' => $this->intro ];
        return $rows;
    }
}

$GLOBALS['wpdb'] = new Catalogue_Text_Test_Database();
$GLOBALS['iarf_lms_catalogue_equivalent_languages'] = [];
$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require_once $plugin . 'inc/lms/services/class-catalogue-header-service.php';
require_once $plugin . 'inc/seo-handler.php';

function catalogue_text_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

// A signed-in member's catalogue carries no course list and no catalogue structured data. This block runs
// before the first visitor read, because that read fills the per-request course memo.
final class IARF_Course_Service {
    public static int $reads = 0;
    /** @var array<int,mixed> The options of the last course read. */
    public static array $last_options = [];
    public function get_courses( $scope, $user_id, array $options = [] ): array {
        unset( $scope, $user_id );
        ++self::$reads;
        self::$last_options = $options;
        return [];
    }
}
final class IARF_LMS_Access_Policy {
    public static function can_view_overview( $course, $user_id ): bool {
        unset( $course, $user_id );
        return true;
    }
}
$_SERVER['REQUEST_URI'] = '/network/courses/';
$GLOBALS['viewer_signed_in'] = true;
$member_document = iarf_lms_filter_non_course_seo_document( [ 'schema' => [] ] );
catalogue_text_assert( 0 === IARF_Course_Service::$reads, 'a signed-in member\'s catalogue reads no course list' );
catalogue_text_assert(
    array() === array_intersect( [ 'ItemList', 'CollectionPage' ], array_column( $member_document['schema'], '@type' ) ),
    'a signed-in member\'s catalogue carries no catalogue structured data'
);
catalogue_text_assert( 'E-Learning Platform' === $member_document['title'], 'a signed-in member keeps the catalogue title' );

$GLOBALS['viewer_signed_in'] = false;
$visitor_document = iarf_lms_filter_non_course_seo_document( [ 'schema' => [] ] );
catalogue_text_assert( array( 'fields' => 'card' ) === IARF_Course_Service::$last_options, 'a visitor\'s structured data reads the course cards' );
catalogue_text_assert( 1 === IARF_Course_Service::$reads, 'a visitor\'s catalogue reads the course list once per request' );
catalogue_text_assert(
    in_array( 'ItemList', array_column( $visitor_document['schema'], '@type' ), true ),
    'a visitor\'s catalogue keeps its course list'
);

// Nothing written yet: the page keeps the fallbacks, with no organisation name in them.
$GLOBALS['wpdb']->header = null;
$GLOBALS['wpdb']->intro = null;
$html = iarf_lms_render_public_catalogue_ssr();
catalogue_text_assert(
    str_contains( $html, '<h1 id="iarf-lms-ssr-title">E-Learning Platform</h1>' ),
    'with nothing written, the heading keeps the default catalogue title'
);
catalogue_text_assert(
    str_contains( $html, '<p>Explore courses, webinars, discussion series, and event recordings.</p>' ),
    'with nothing written, the introduction keeps a sentence without the organisation name'
);
$document = iarf_lms_build_catalogue_seo_document( [ 'schema' => [] ] );
catalogue_text_assert( 'E-Learning Platform' === $document['title'], 'the search document keeps the default title when nothing is written' );

// The editors' title and introduction are what the page, its structured data and its crawlers read.
$GLOBALS['wpdb']->header = [ 'title' => 'Learning for Religious Freedom' ];
$GLOBALS['wpdb']->intro = '<p>Courses &amp; <strong>recordings</strong> from our partners.</p>';
$html = iarf_lms_render_public_catalogue_ssr();
catalogue_text_assert(
    str_contains( $html, '<h1 id="iarf-lms-ssr-title">Learning for Religious Freedom</h1>' ),
    'the server-rendered heading shows the catalogue title the editors wrote'
);
catalogue_text_assert(
    str_contains( $html, '<p>Courses &amp; recordings from our partners.</p>' ),
    'the server-rendered introduction shows the text the editors wrote, as plain text'
);
catalogue_text_assert( ! str_contains( $html, 'International Association' ), 'no fixed organisation sentence is rendered' );

$document = iarf_lms_build_catalogue_seo_document( [ 'schema' => [] ] );
catalogue_text_assert( 'Learning for Religious Freedom' === $document['title'], 'the search document carries the title the editors wrote' );
catalogue_text_assert(
    'Courses & recordings from our partners.' === $document['description'],
    'the search document carries the introduction the editors wrote, as plain text'
);

/** The head a neutral site prints for a request: the head callbacks the plugin registered, run in order. */
function neutral_head_for( string $path, bool $network_page ): string {
    $_SERVER['REQUEST_URI'] = $path;
    $GLOBALS['network_app_page'] = $network_page ? 'iarf_network' : '';
    ob_start();
    foreach ( $GLOBALS['wp_head_callbacks'] ?? [] as $callback ) {
        $callback();
    }
    return (string) ob_get_clean();
}

// Without the theme, the catalogue has its own head, and the other Network pages stay out of the index.
$catalogue_head = neutral_head_for( '/network/courses/', true );
catalogue_text_assert(
    str_contains( $catalogue_head, '<title>Learning for Religious Freedom</title>' ),
    'a neutral site gives the catalogue its own title'
);
$calendar_head = neutral_head_for( '/network/calendar/', true );
catalogue_text_assert(
    str_contains( $calendar_head, '<meta name="robots" content="noindex">' ),
    'a neutral site keeps other Network pages out of the index'
);
$roster_share_head = neutral_head_for( '/network/roster/share/guest-token-value/', true );
catalogue_text_assert(
    str_contains( $roster_share_head, '<meta name="robots" content="noindex">' ),
    'a shared roster page is kept out of the index'
);
catalogue_text_assert(
    '' === neutral_head_for( '/about-us/', false ),
    'a neutral site leaves the pages that are not Network pages alone'
);

echo "Catalogue text tests passed.\n";
