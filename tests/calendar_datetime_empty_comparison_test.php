<?php
/**
 * The Calendar's date queries never compare a DATETIME column with an empty string.
 *
 * MySQL 8.0.16 and later refuse that comparison (error 1525), so an event list
 * built from such a query comes back empty with no error on screen. SQLite, which
 * the other Calendar query tests run on, accepts it, so this test captures the SQL
 * that the real query builders produce and checks it instead.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = null ) { return $text; }
function esc_sql( $value ) { return is_array( $value ) ? array_map( 'addslashes', $value ) : addslashes( (string) $value ); }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function get_option( $key, $default = false ) { return $default; }
function current_time( $type, $gmt = 0 ) { return '2026-12-25 10:00:00'; }
function get_current_user_id() { return 0; }
function is_user_logged_in() { return false; }
function current_user_can( $capability ) { return false; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
class WP_REST_Controller {}

/** Records every statement and answers with nothing: the test reads the SQL, not the rows. */
final class Calendar_Datetime_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $queries = [];

    public function prepare( $sql, ...$params ) {
        if ( 1 === count( $params ) && is_array( $params[0] ) ) {
            $params = $params[0];
        }
        $index = 0;
        return preg_replace_callback( '/%[dsi]/', function ( $match ) use ( &$index, $params ) {
            $value = $params[ $index++ ] ?? '';
            if ( '%d' === $match[0] ) {
                return (string) (int) $value;
            }
            if ( '%i' === $match[0] ) {
                return '`' . str_replace( '`', '``', (string) $value ) . '`';
            }
            return "'" . addslashes( (string) $value ) . "'";
        }, (string) $sql );
    }
    public function get_results( $sql, $output = null ) { $this->queries[] = (string) $sql; return []; }
    public function get_row( $sql, $output = null, $y = 0 ) { $this->queries[] = (string) $sql; return null; }
    public function get_var( $sql ) {
        $this->queries[] = (string) $sql;
        return preg_match( "/SHOW TABLES LIKE '([^']*)'/", (string) $sql, $match ) ? $match[1] : 0;
    }
    public function get_col( $sql ) { $this->queries[] = (string) $sql; return []; }
    public function query( $sql ) { $this->queries[] = (string) $sql; return 0; }
    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
    public function get_charset_collate() { return ''; }
}

$GLOBALS['wpdb'] = new Calendar_Datetime_Test_Wpdb();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
$events_module = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events';
require_once $events_module . '/class-events-repository.php';
require_once $events_module . '/calendar/includes/rest-api/class-iarf-cal-rest-worship-series-preview-controller.php';

$failures = [];
$checks   = 0;

// A DATETIME column (optionally qualified) compared with an empty string, or NULLIF'd against one.
$pattern = "/\\b(?:[A-Za-z_]+\\.)?(?:start_date|end_date)\\s*(?:=|!=|<>)\\s*''|NULLIF\\(\\s*(?:[A-Za-z_]+\\.)?(?:start_date|end_date)\\s*,\\s*''\\s*\\)/";

$run = function ( string $label, callable $call ) use ( $pattern, &$failures, &$checks ) {
    $GLOBALS['wpdb']->queries = [];
    try {
        $call();
    } catch ( Throwable $error ) {
        $failures[] = "{$label}: {$error->getMessage()}";
        return;
    }
    foreach ( $GLOBALS['wpdb']->queries as $sql ) {
        $checks++;
        if ( preg_match( $pattern, $sql, $match ) ) {
            $failures[] = "{$label} compares a date with an empty string: {$match[0]}";
        }
    }
};

$category_args = [
    [],
    [ 'upcoming' => true ],
    [ 'upcoming' => false ],
    [ 'requires_start_date' => true, 'categories_exclude' => [ 3 ] ],
    [ 'orderby' => 'start_date', 'order' => 'DESC', 'prioritize_highlighted' => true ],
];
foreach ( $category_args as $args ) {
    $run( 'get_events_with_categories ' . json_encode( $args ), static fn() => IARF_Cal_Database::get_events_with_categories( $args ) );
}

$run( 'IARF_Events_Repository::personal_event_rows', static fn() => IARF_Events_Repository::personal_event_rows( [ 7 ], [ 11 ], [], [], '2026-12-01 00:00:00', '2027-01-31 23:59:59' ) );
$run( 'IARF_Cal_Worship_Series_Preview::check_overlaps', static fn() => IARF_Cal_Worship_Series_Preview::check_overlaps( [ [ 'start_utc' => '2027-01-10 10:00:00', 'end_utc' => '2027-01-10 11:00:00' ] ], [ [ 'entity_id' => 5, 'offering_id' => 'morning' ] ], 7 ) );

if ( $failures ) {
    fwrite( STDERR, implode( "\n", $failures ) . "\n" );
    fwrite( STDERR, count( $failures ) . " of {$checks} captured statements failed\n" );
    exit( 1 );
}
echo "calendar DATETIME comparisons: {$checks} captured statements checked\n";
