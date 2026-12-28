<?php
/**
 * A calendar search reaches stored event text whether the member typed the letters or the folded form.
 *
 * Stored text keeps its letters, and the database collation does not read ł as l, so the statement the
 * calendar builds must try both spellings of a word, and an excluded word must be left out in both. The test
 * runs the real provider over the real query builder and the real calendar database, with a recording $wpdb,
 * and reads the statement that reaches the database.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

function __( $text, $domain = 'default' ) { unset( $domain ); return $text; }
function _x( $text, $context, $domain = 'default' ) { unset( $context, $domain ); return $text; }
function _n( $single, $plural, $number, $domain = 'default' ) { unset( $domain ); return (int) $number === 1 ? $single : $plural; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return esc_html( $text ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_strip_all_tags( $value, $remove_breaks = false ) { unset( $remove_breaks ); return strip_tags( (string) $value ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, (array) $args ); }
function get_locale() { return 'en_US'; }
/** As WordPress folds the letters it has an ASCII form for. */
function remove_accents( $text ) {
    return strtr( (string) $text, [
        'á' => 'a', 'é' => 'e', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a', 'ß' => 's',
        'ł' => 'l', 'Ł' => 'L', 'ø' => 'o', 'æ' => 'ae', 'đ' => 'd', 'ź' => 'z', 'ż' => 'z', 'ś' => 's', 'ń' => 'n',
    ] );
}
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function do_action( ...$args ) { return null; }
function apply_filters( $tag, $value, ...$args ) { unset( $tag, $args ); return $value; }
function get_option( $name, $default = false ) { unset( $name ); return $default; }
function get_current_user_id() { return 0; }
function is_user_logged_in() { return false; }
function current_user_can( ...$args ) { unset( $args ); return false; }
function is_super_admin( $user_id = 0 ) { unset( $user_id ); return false; }
function current_time( $type, $gmt = 0 ) { unset( $gmt ); return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_date( $format, $timestamp = null, $timezone = null ) { unset( $timezone ); return gmdate( $format, $timestamp ?? time() ); }

/** Prepares like $wpdb and records each statement it is asked to run. */
final class Calendar_Search_WPDB {
    public $prefix = 'wp_';
    public $queries = [];

    public function esc_like( $text ) {
        return addcslashes( (string) $text, '_%\\' );
    }

    public function prepare( $query, ...$args ) {
        if ( isset( $args[0] ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback( '/%[sd]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? '';
            return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, (string) $query );
    }

    public function get_results( $query ) {
        $this->queries[] = (string) $query;
        return [];
    }

    public function get_var( $query ) {
        $this->queries[] = (string) $query;
        return 0;
    }

    public function get_col( $query ) {
        $this->queries[] = (string) $query;
        return [];
    }

    public function get_row( $query ) {
        $this->queries[] = (string) $query;
        return null;
    }

    public function query( $query ) {
        $this->queries[] = (string) $query;
        return 0;
    }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin . '/inc/plain-text.php';
require $plugin . '/inc/services/class-search-query.php';
require $plugin . '/inc/services/class-search-access-context.php';
require $plugin . '/inc/services/class-search-result.php';
require $plugin . '/inc/services/class-search-provider.php';
require $plugin . '/inc/services/class-search-provider-base.php';
require $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-network-search-provider.php';

function calendar_search_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

/** The event statement the calendar sent for the last search. */
function calendar_search_statement( Calendar_Search_WPDB $db ): string {
    foreach ( $db->queries as $query ) {
        if ( str_contains( $query, 'e.title' ) ) {
            return $query;
        }
    }
    return '';
}

$db = new Calendar_Search_WPDB();
$GLOBALS['wpdb'] = $db;

// A signed-out visitor: the context is built the way the access context builds it, without reading the request.
$context_class = new ReflectionClass( IARF_Search_Access_Context::class );
$context = $context_class->newInstanceWithoutConstructor();
$constructor = $context_class->getConstructor();
$constructor->setAccessible( true );
$constructor->invoke( $context, [
    'user_id'           => 0,
    'effective_user_id' => 0,
    'account_state'     => 'anonymous',
    'is_admin'          => false,
    'member_access'     => false,
] );
$provider = new IARF_Cal_Network_Search_Provider();

$provider->search( IARF_Search_Query::from_values( [ 'term' => 'Łódź' ] ), $context );
$sql = calendar_search_statement( $db );
calendar_search_check( str_contains( $sql, "(e.title LIKE '%łódź%'" ), 'a search for Łódź asks the stored title for the letters as typed' );
calendar_search_check( str_contains( $sql, "(e.title LIKE '%lodz%'" ), 'a search for Łódź also asks for the folded spelling' );
calendar_search_check( str_contains( $sql, ') OR (e.title LIKE \'%' ), 'the two spellings are alternatives, so either one finds the event' );

$db->queries = [];
$provider->search( IARF_Search_Query::from_values( [ 'term' => 'board -Łódź' ] ), $context );
$sql = calendar_search_statement( $db );
calendar_search_check( str_contains( $sql, "(e.title NOT LIKE '%łódź%'" ), 'an excluded word is left out when it is typed as written' );
calendar_search_check( str_contains( $sql, "(e.title NOT LIKE '%lodz%'" ), 'an excluded word is left out in its folded spelling too' );
calendar_search_check( str_contains( $sql, ') AND (e.title NOT LIKE \'%' ), 'an excluded word has to be absent in every spelling' );

$db->queries = [];
$provider->search( IARF_Search_Query::from_values( [ 'term' => 'board' ] ), $context );
$sql = calendar_search_statement( $db );
calendar_search_check( str_contains( $sql, "(e.title LIKE '%board%'" ), 'an ordinary word is still searched' );
calendar_search_check( substr_count( $sql, "(e.title LIKE '%board%'" ) === 1, 'an ordinary word is asked for once in the search, not repeated' );

echo "Calendar search spelling tests passed.\n";
