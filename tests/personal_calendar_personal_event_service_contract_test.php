<?php
/** Executable local tests for the actor-owned private calendar event service. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_action() {}
function add_filter() {}
function do_action( $hook, ...$args ) { $GLOBALS['personal_event_actions'][] = array( $hook, $args ); }
function get_option( $key ) { return $GLOBALS['personal_event_options'][ $key ] ?? false; }
function update_option( $key, $value ) { $GLOBALS['personal_event_options'][ $key ] = $value; return true; }
function dbDelta( $sql ) { $GLOBALS['personal_event_schema'] = (string) $sql; return array(); }
function current_time( $type, $gmt = false ) { unset( $type, $gmt ); return '2026-08-26 12:00:00'; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

final class Personal_Event_Test_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $rows = array();
    public $queries = array();
    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return preg_replace_callback( '/%[dsf]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? '';
            if ( 's' === $match[0][1] ) return "'" . str_replace( "'", "''", (string) $value ) . "'";
            return (string) (int) $value;
        }, $query );
    }
    public function get_var( $query ) {
        return false !== strpos( $query, 'SHOW TABLES' ) ? $this->prefix . 'iarf_personal_calendar_events' : null;
    }
    public function get_row( $query ) {
        $this->queries[] = $query;
        preg_match( '/user_id\s*=\s*(\d+)/', $query, $user_match );
        preg_match( '/\bid\s*=\s*(\d+)/', $query, $id_match );
        $user = (int) ( $user_match[1] ?? 0 );
        $id = (int) ( $id_match[1] ?? 0 );
        foreach ( $this->rows as $row ) {
            if ( $user && (int) $row['user_id'] !== $user ) continue;
            if ( $id && (int) $row['id'] !== $id ) continue;
            if ( false !== strpos( $query, 'idempotency_key' ) && preg_match( "/idempotency_key\s*=\s*'([^']*)'/", $query, $key_match ) && $row['idempotency_key'] !== $key_match[1] ) continue;
            return (object) $row;
        }
        return null;
    }
    public function get_results( $query, $format = null ) {
        unset( $format );
        $this->queries[] = $query;
        if ( false === strpos( $query, 'SELECT id FROM' ) ) return array();
        preg_match( '/user_id\s*=\s*(\d+)/', $query, $match );
        $user = (int) ( $match[1] ?? 0 );
        return array_map( static function( $row ) { return (object) array( 'id' => $row['id'] ); }, array_values( array_filter( $this->rows, static function( $row ) use ( $user ) { return (int) $row['user_id'] === $user; } ) ) );
    }
    public function insert( $table, $data, $formats ) {
        unset( $table, $formats );
        $this->insert_id = count( $this->rows ) + 1;
        $data['id'] = $this->insert_id;
        $this->rows[] = $data;
        return 1;
    }
    public function query( $query ) {
        $this->queries[] = $query;
        preg_match( '/\bid\s*=\s*(\d+)/', $query, $id_match );
        preg_match( '/user_id\s*=\s*(\d+)/', $query, $user_match );
        preg_match( '/revision\s*=\s*(\d+)/', $query, $revision_match );
        $id = (int) ( $id_match[1] ?? 0 );
        $user = (int) ( $user_match[1] ?? 0 );
        $revision = (int) ( $revision_match[1] ?? 0 );
        foreach ( $this->rows as $index => &$row ) {
            if ( $user && (int) $row['user_id'] !== $user ) continue;
            if ( $id && (int) $row['id'] !== $id ) continue;
            if ( $revision && (int) $row['revision'] !== $revision ) continue;
            if ( 0 === strpos( ltrim( $query ), 'DELETE' ) ) { unset( $this->rows[ $index ] ); return 1; }
            $row['revision']++;
            if ( preg_match( "/title\s*=\s*'([^']*)'/", $query, $title_match ) ) $row['title'] = $title_match[1];
            return 1;
        }
        unset( $row );
        return 0;
    }
}

$GLOBALS['wpdb'] = new Personal_Event_Test_WPDB();
$GLOBALS['personal_event_actions'] = array();
$GLOBALS['personal_event_options'] = array();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-event-service.php';

function personal_event_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Private personal event test failed: {$message}\n" ); exit( 1 ); }
}

$service = new IARF_Personal_Calendar_Event_Service();
IARF_Personal_Calendar_Event_Service::install_schema();
$schema = $GLOBALS['personal_event_schema'];
foreach ( array( 'user_id', 'title', 'starts_at', 'ends_at', 'start_date', 'end_date', 'idempotency_key', 'request_hash', 'actor_idempotency', 'actor_timed_range', 'actor_all_day_range' ) as $field ) personal_event_assert( false !== strpos( $schema, $field ), "schema contains {$field}" );

$payload = array(
    'title' => 'Private focus block', 'description' => 'Only the owner should see this.', 'location' => 'Desk',
    'starts_at' => '2026-08-27T10:00:00+02:00', 'ends_at' => '2026-08-27T11:00:00+02:00',
    'timezone' => 'Europe/Warsaw', 'idempotency_key' => 'private-focus-block-v1',
);
$created = $service->create( 7, $payload );
personal_event_assert( ! is_wp_error( $created ), 'timed event is created' );
personal_event_assert( '2026-08-27T08:00:00Z' === $created['starts_at'], 'timed start is normalized to UTC' );
personal_event_assert( 7 === $created['user_id'] && false === $created['idempotency_replay'] && false === $created['replayed'], 'created event is actor-scoped' );
$replay = $service->create( 7, $payload );
personal_event_assert( ! is_wp_error( $replay ) && true === $replay['idempotency_replay'] && true === $replay['replayed'], 'same actor/key/hash replays' );
$conflict_payload = $payload;
$conflict_payload['title'] = 'Different payload';
$conflict = $service->create( 7, $conflict_payload );
personal_event_assert( is_wp_error( $conflict ) && 409 === $conflict->get_error_data()['status'], 'same actor/key/different hash conflicts' );
$preview = $service->preview( 7, array(
    'title' => 'Preview only', 'start' => '2026-08-28T10:00:00Z', 'end' => '2026-08-28T11:00:00Z', 'timezone' => 'UTC',
) );
personal_event_assert( ! is_wp_error( $preview ) && true === $preview['preview'] && 0 === $preview['id'], 'preview validates without persisting' );

$other_actor = $service->get( 8, $created['id'] );
personal_event_assert( is_wp_error( $other_actor ) && 404 === $other_actor->get_error_data()['status'], 'get enforces actor predicate' );
personal_event_assert( false !== strpos( end( $GLOBALS['wpdb']->queries ), 'user_id' ), 'SQL includes user ownership predicate' );

$all_day = $service->create( 7, array( 'title' => 'Private day', 'all_day' => true, 'start_date' => '2026-09-01', 'end_date' => '2026-09-03', 'timezone' => 'Europe/Warsaw', 'idempotency_key' => 'private-all-day-v1' ) );
personal_event_assert( ! is_wp_error( $all_day ) && true === $all_day['all_day'] && '2026-09-03' === $all_day['end_date'], 'all-day end is exclusive' );

$updated = $service->update( 7, $created['id'], array( 'title' => 'Private focus block moved', 'expected_revision' => 1 ) );
personal_event_assert( ! is_wp_error( $updated ) && 2 === $updated['revision'], 'update atomically advances revision' );
$stale = $service->update( 7, $created['id'], array( 'title' => 'stale', 'expected_revision' => 1 ) );
personal_event_assert( is_wp_error( $stale ) && 409 === $stale->get_error_data()['status'], 'stale update conflicts' );
$post_update_replay = $service->create( 7, $payload );
personal_event_assert( ! is_wp_error( $post_update_replay ) && true === $post_update_replay['replayed'], 'create idempotency identity survives later updates' );

$deleted = $service->delete( 7, $created['id'], 2 );
personal_event_assert( ! is_wp_error( $deleted ) && true === $deleted['deleted'], 'delete hard-removes with CAS' );
personal_event_assert( 4 === count( $GLOBALS['personal_event_actions'] ), 'create/update/delete emit exactly one action each' );
$erasure = $service->erase_user( 7 );
personal_event_assert( ! is_wp_error( $erasure ) && 1 === $erasure['removed'], 'erasure removes remaining actor-owned event' );
personal_event_assert( 5 === count( $GLOBALS['personal_event_actions'] ), 'erasure emits cancellation action for removed ID' );

echo "Private personal calendar event service tests passed.\n";
