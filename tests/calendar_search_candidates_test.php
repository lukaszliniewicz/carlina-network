<?php
/**
 * An event search checks who may see each candidate before it reads anything else from it, matches the candidates on what
 * their display shows, and prepares for display only the events that match. The tags of all candidates come in one query.
 * A hidden event, its title, place and tags never reach the result or the preparation, and an editor still finds an
 * archived or private event by the status word that its title shows.
 *
 * The test runs the real search provider over the real calendar query, with a recording $wpdb that answers the event
 * statement with the candidates below and the tag statements from the same rows. The preparation is a stand-in that
 * counts its calls and reads one event's tags, as the real preparation does, when the batch has no entry for it.
 *
 * Run with: php tests/calendar_search_candidates_test.php
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['candidate_test'] = [ 'viewer' => 0, 'prepared' => [], 'batches' => 0 ];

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
function add_filter( ...$args ) { unset( $args ); }
function do_action( ...$args ) { unset( $args ); }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function strip_shortcodes( $content ) { return preg_replace( '/\[[^\]]*\]/', '', (string) $content ); }
function rest_sanitize_boolean( $value ) { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
function remove_accents( $text ) { return (string) $text; }
function apply_filters( $tag, $value, ...$args ) { unset( $tag, $args ); return $value; }
function get_option( $name, $default = false ) { unset( $name ); return $default; }
function wp_kses_post( $content ) { return (string) $content; }
function wpautop( $text ) { return '<p>' . (string) $text . '</p>'; }
function get_current_user_id() { return (int) $GLOBALS['candidate_test']['viewer']; }
function is_user_logged_in() { return $GLOBALS['candidate_test']['viewer'] > 0; }
/** The viewer with id 5 is an editor who may moderate events; nobody else may. */
function current_user_can( ...$args ) { unset( $args ); return 5 === get_current_user_id(); }
function user_can( $user_id, $capability ) { unset( $capability ); return 5 === (int) $user_id; }
function is_super_admin( $user_id = 0 ) { unset( $user_id ); return false; }
class WP_Error {}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function esc_sql( $value ) { return addslashes( (string) $value ); }

final class Candidate_Test_WPDB {
    public $prefix = 'wp_';
    public $candidates = [];
    public $tags = [];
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
            return array_map( static fn( $row ) => (object) $row, $this->candidates );
        }
        if ( str_contains( (string) $query, 'et.event_id IN' ) ) {
            $rows = [];
            foreach ( $this->tags as $event_id => $names ) {
                foreach ( $names as $name ) {
                    $rows[] = (object) [ 'event_id' => $event_id, 'tag_name' => $name ];
                }
            }
            return $rows;
        }
        return [];
    }

    public function get_col( $query ) {
        $this->queries[] = (string) $query;
        if ( preg_match( '/et\.event_id = (\d+)/', (string) $query, $match ) ) {
            return $this->tags[ (int) $match[1] ] ?? [];
        }
        return [];
    }

    public function get_var( $query ) {
        $this->queries[] = (string) $query;
        return 0;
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

// The preparation reads the tags of one event itself only when the batch has no entry for it, as the real one does.
class IARF_Cal_Helpers {
    public static function prepare_event_for_display( $event, $parent_event = null, $tags_by_event = array() ) {
        unset( $parent_event );
        $id = (int) $event->id;
        $GLOBALS['candidate_test']['prepared'][] = $id;
        if ( ! array_key_exists( $id, (array) $tags_by_event ) ) {
            IARF_Cal_Database::get_event_tags( $id );
        }
        $event->tags = (array) ( $tags_by_event[ $id ] ?? IARF_Cal_Database::get_event_tags( $id ) );
        $event->organisers = IARF_Cal_Database::get_event_organisers( $event );
        if ( 'archived' === ( $event->status ?? '' ) && $GLOBALS['candidate_test']['viewer'] > 0 && user_can( $GLOBALS['candidate_test']['viewer'], 'moderate' ) ) {
            $event->title = '[ARCHIVED] ' . $event->title;
        }
        if ( 'private' === ( $event->status ?? '' ) && $GLOBALS['candidate_test']['viewer'] > 0 && user_can( $GLOBALS['candidate_test']['viewer'], 'moderate' ) ) {
            $event->title = '[PRIVATE] ' . $event->title;
        }
        return $event;
    }
    public static function get_event_url( $event ) { return 'https://example.test/event/' . $event->id; }
    /** The rule of the real display: an editor reads the status in front of the title of an archived or private event. */
    public static function display_title( $event, $viewer_editor ) {
        $title = (string) $event->title;
        if ( $viewer_editor && 'archived' === ( $event->status ?? '' ) ) return '[ARCHIVED] ' . $title;
        if ( $viewer_editor && 'private' === ( $event->status ?? '' ) ) return '[PRIVATE] ' . $title;
        return $title;
    }
    public static function display_description( $description ) { return empty( $description ) ? $description : wpautop( wp_kses_post( $description ) ); }
    public static function prewarm_lms_enrollments( $events ) { $GLOBALS['candidate_test']['batches'] += 1; unset( $events ); }
    public static function prewarm_contributors( $events ) { $GLOBALS['candidate_test']['batches'] += 1; unset( $events ); }
}
require $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-network-search-provider.php';

function candidate_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar search candidates test failed: {$message}\n" );
        exit( 1 );
    }
}

/** A row as the events query returns it. Tags are kept apart, as the batch tag query returns them. */
function candidate_row( int $id, string $title, array $extra = [] ): array {
    return array_merge( [
        'id' => $id,
        'title' => $title,
        'description' => '',
        'start_date' => null,
        'end_date' => null,
        'all_day' => 0,
        'event_timezone' => 'UTC',
        'status' => 'approved',
        'event_type' => 'single',
        'category_id' => 1,
        'category_name' => 'Governance',
        'allowed_users' => null,
        'working_group_id' => 0,
        'created_by' => 1,
        'created_at' => '2026-12-01 10:00:00',
        'highlighted' => 0,
        'organisers' => null,
        'organiser_detail' => null,
        'location_detail' => '',
        'country' => '',
    ], $extra );
}

$wpdb = new Candidate_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;

$wpdb->candidates = [
    candidate_row( 1, 'Meeting Warsaw' ),
    candidate_row( 2, 'Plenary session', [ 'description' => 'Notes for the Meeting of trustees' ] ),
    candidate_row( 3, 'Budget talk', [ 'location_detail' => 'Meeting room B' ] ),
    candidate_row( 4, 'Quiet evening' ),
    candidate_row( 5, 'Lecture', [ 'category_name' => 'Meeting series' ] ),
    candidate_row( 6, 'Budget review' ),
    candidate_row( 7, 'Meeting secret', [ 'status' => 'pending' ] ),
    candidate_row( 8, 'Meeting restricted', [ 'allowed_users' => '99' ] ),
];
for ( $id = 9; $id <= 120; ++$id ) {
    $wpdb->candidates[] = candidate_row( $id, 'Lecture ' . $id );
}
$wpdb->tags = [ 4 => [ 'Meeting' ] ];

$context_class = new ReflectionClass( IARF_Search_Access_Context::class );
$constructor = $context_class->getConstructor();
$constructor->setAccessible( true );
$make_context = static function ( int $user_id, bool $member ) use ( $context_class, $constructor ) {
    $context = $context_class->newInstanceWithoutConstructor();
    $constructor->invoke( $context, [
        'user_id' => $user_id,
        'effective_user_id' => $user_id,
        'account_state' => $member ? 'approved' : 'anonymous',
        'is_admin' => false,
        'member_access' => $member,
    ] );
    return $context;
};

// A signed-out visitor sees the approved events that match, and nothing else: not the pending or the restricted ones.
$provider = new IARF_Cal_Network_Search_Provider();
$results = $provider->search( IARF_Search_Query::from_values( [ 'term' => 'meeting' ] ), $make_context( 0, false ) );
$ids = array_map( static fn( $result ) => (int) $result['id'], $results );
sort( $ids );
candidate_assert( [ 1, 2, 3, 4, 5 ] === $ids, 'A visitor must find exactly the visible events that match: ' . implode( ',', $ids ) );

$prepared = array_unique( $GLOBALS['candidate_test']['prepared'] );
sort( $prepared );
candidate_assert( [ 1, 2, 3, 4, 5 ] === $prepared, 'Only the events that match may be prepared for display; prepared: ' . implode( ',', $prepared ) );
candidate_assert( ! in_array( 7, $GLOBALS['candidate_test']['prepared'], true ) && ! in_array( 8, $GLOBALS['candidate_test']['prepared'], true ), 'A hidden event must not be prepared.' );

$tag_statements = count( array_filter( $wpdb->queries, static fn( $query ) => str_contains( $query, 'et.event_id IN' ) ) );
$per_event_tag_statements = count( array_filter( $wpdb->queries, static fn( $query ) => str_contains( $query, 'et.event_id = ' ) ) );
candidate_assert( 1 === $tag_statements, 'The tags of all candidates must come in one query.' );
candidate_assert( 0 === $per_event_tag_statements, 'Preparing a matching event must not read its tags again.' );

// Editors also find what the title shows: a private event by its word, and an archived one with its status in front.
$GLOBALS['candidate_test']['viewer'] = 5;
$wpdb->candidates[] = candidate_row( 200, 'Board notes', [ 'status' => 'private' ] );
$wpdb->candidates[] = candidate_row( 201, 'Minutes', [ 'status' => 'archived' ] );
$editor_results = $provider->search( IARF_Search_Query::from_values( [ 'term' => 'private' ] ), $make_context( 5, true ) );
$editor_titles = array_map( static fn( $result ) => (string) $result['title'], $editor_results );
candidate_assert( in_array( '[PRIVATE] Board notes', $editor_titles, true ), 'An editor must find a private event by its shown status word: ' . implode( ' | ', $editor_titles ) );
$archived = $provider->search( IARF_Search_Query::from_values( [ 'term' => 'archived' ] ), $make_context( 5, true ) );
$archived_titles = array_map( static fn( $result ) => (string) $result['title'], $archived );
candidate_assert( in_array( '[ARCHIVED] Minutes', $archived_titles, true ), 'An editor must see the archived status in the title of an archived event.' );

echo 'Calendar search candidates test passed (prepared ' . count( $GLOBALS['candidate_test']['prepared'] ) . ' events, ' . $tag_statements . ' batch tag statement, ' . $per_event_tag_statements . " per-event tag statements).\n";
