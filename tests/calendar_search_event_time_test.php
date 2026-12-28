<?php
/**
 * A global or group search result for an event shows when it happens in the event's own zone, with the zone's name, and
 * an all-day event shows only its date. The result used to print the stored UTC clock reading as if it were the site's,
 * so a 19:00 meeting in Warsaw (stored as 18:00 UTC) was listed at 18:00.
 *
 * The test runs the real search provider over the real calendar query, with a recording $wpdb that answers the
 * event statement with the rows below. WordPress's date_i18n() and wp_date() are stood in with the behaviour of
 * WordPress 7.2 (see ref/wordpress/wp-includes/functions.php), and the site's zone is Europe/Warsaw.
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
function add_action( ...$args ) { unset( $args ); }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function add_filter( ...$args ) { unset( $args ); }
function do_action( ...$args ) { unset( $args ); }
function strip_shortcodes( $content ) { return preg_replace( '/\[[^\]]*\]/', '', (string) $content ); }
function rest_sanitize_boolean( $value ) { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
function remove_accents( $text ) { return (string) $text; }
function apply_filters( $tag, $value, ...$args ) { unset( $tag, $args ); return $value; }
function get_option( $name, $default = false ) {
    $options = array( 'date_format' => 'F j, Y', 'time_format' => 'g:i a' );
    return $options[ $name ] ?? $default;
}
function get_current_user_id() { return 0; }
function is_user_logged_in() { return false; }
function current_user_can( ...$args ) { unset( $args ); return false; }
function is_super_admin( $user_id = 0 ) { unset( $user_id ); return false; }
function current_time( $type, $gmt = 0 ) { unset( $gmt ); return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
function wp_timezone() { return new DateTimeZone( 'Europe/Warsaw' ); }

/** As WordPress 7.2 formats a timestamp in a zone. */
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $date = new DateTime( '@' . ( $timestamp ?? time() ) );
    $date->setTimezone( $timezone ?? wp_timezone() );
    return $date->format( $format );
}

/** As WordPress 7.2 date_i18n() treats a timestamp made by a UTC strtotime() call: the UTC clock reading is kept. */
function date_i18n( $format, $timestamp_with_offset = false ) {
    $local_time = gmdate( 'Y-m-d H:i:s', $timestamp_with_offset );
    $datetime = date_create( $local_time, wp_timezone() );
    return wp_date( $format, $datetime->getTimestamp(), wp_timezone() );
}

/** Prepares like $wpdb and answers the event statement with the rows the test sets. */
final class Search_Time_WPDB {
    public $prefix = 'wp_';
    public $rows = [];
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
        if ( str_contains( (string) $query, 'FROM wp_iarf_cal_events e' ) ) {
            return array_map( static fn( $row ) => (object) $row, $this->rows );
        }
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

// The provider calls the calendar's display helper for each row; the rows are already in display shape here.
class IARF_Cal_Helpers {
    public static function prepare_event_for_display( $event ) { return $event; }
    public static function get_event_url( $event ) { return 'https://example.test/event/' . $event->id; }
    public static function prewarm_lms_enrollments( $events ) { unset( $events ); }
    public static function prewarm_contributors( $events ) { unset( $events ); }
    public static function display_title( $event, $viewer_editor ) { unset( $viewer_editor ); return (string) $event->title; }
    public static function display_description( $description ) { return (string) $description; }
}
class WP_Error {}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
require $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-network-search-provider.php';

function search_time_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['search_time_assertions'] = ( $GLOBALS['search_time_assertions'] ?? 0 ) + 1;
}

/** A row as the events query returns it. */
function search_time_row( int $id, string $title, ?string $start, array $extra = array() ): array {
    return array_merge( array(
        'id' => $id,
        'title' => $title,
        'description' => '',
        'start_date' => $start,
        'end_date' => null,
        'all_day' => 0,
        'event_timezone' => 'Europe/Warsaw',
        'status' => 'approved',
        'event_type' => 'parent',
        'category_id' => 1,
        'category_name' => 'Governance',
        'allowed_users' => null,
        'working_group_id' => 0,
        'created_by' => 0,
        'created_at' => '2026-12-01 10:00:00',
        'highlighted' => 0,
    ), $extra );
}

$wpdb = new Search_Time_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->rows = array(
    search_time_row( 1, 'Meeting Warsaw', '2027-01-12 18:00:00' ),
    search_time_row( 2, 'Meeting Prague all day', '2027-03-04 23:00:00', array( 'all_day' => 1, 'event_timezone' => 'Europe/Prague', 'category_name' => 'Festival' ) ),
    search_time_row( 3, 'Meeting undated', null ),
    search_time_row( 4, 'Meeting in UTC', '2027-01-12 18:00:00', array( 'event_timezone' => 'UTC' ) ),
);

// A signed-out visitor, built as the access context builds it.
$context_class = new ReflectionClass( IARF_Search_Access_Context::class );
$context = $context_class->newInstanceWithoutConstructor();
$constructor = $context_class->getConstructor();
$constructor->setAccessible( true );
$constructor->invoke( $context, array(
    'user_id' => 0,
    'effective_user_id' => 0,
    'account_state' => 'anonymous',
    'is_admin' => false,
    'member_access' => false,
) );

$provider = new IARF_Cal_Network_Search_Provider();
$results = $provider->search( IARF_Search_Query::from_values( array( 'term' => 'meeting' ) ), $context );
$meta = array();
foreach ( $results as $result ) {
    $meta[ $result['title'] ] = $result['meta'];
}

search_time_check( 4 === count( $meta ), 'the search finds the four events' );

// A timed event shows the time in its own zone, with the zone's name: 18:00 UTC is 19:00 in Warsaw in January.
search_time_check( 'Tue, Jan 12, 2027 7:00 PM CET · Governance' === $meta['Meeting Warsaw'], 'a timed event shows its time in its own zone, named: ' . $meta['Meeting Warsaw'] );

// An all-day event shows its date only, in its own zone: local midnight on 5 March in Prague.
search_time_check( 'Fri, Mar 5, 2027 · Festival' === $meta['Meeting Prague all day'], 'an all-day event shows its date only, in its own zone: ' . $meta['Meeting Prague all day'] );

// An undated event says so; an event without a zone of its own is shown in UTC.
search_time_check( 'Date to be announced · Governance' === $meta['Meeting undated'], 'an undated event says that its date is to be announced' );
search_time_check( 'Tue, Jan 12, 2027 6:00 PM UTC · Governance' === $meta['Meeting in UTC'], 'an event in UTC shows UTC: ' . $meta['Meeting in UTC'] );

echo 'Calendar search event time test passed (' . (int) ( $GLOBALS['search_time_assertions'] ?? 0 ) . " assertions).\n";
