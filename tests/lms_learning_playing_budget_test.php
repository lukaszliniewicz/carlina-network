<?php

declare(strict_types=1);

// Playing time an enrolment can claim is bounded by the time that has passed since its last stored
// event, plus a grace. One batch cannot claim minutes of watched media without that time passing.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

function playing_budget_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS playing budget test failed: {$message}\n" );
        exit( 1 );
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $value ): int { return abs( (int) $value ); }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $text ): string { return trim( strip_tags( (string) $text ) ); }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value ): string|false { return json_encode( $value ); }
}
if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type, $gmt = 0 ): int|string { return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
}
if ( ! function_exists( 'do_action' ) ) {
    function do_action( ...$args ): void {}
}

// Collaborators outside the service: the feature gate, the membership check and the rollup queue.
final class IARF_LMS_Learning_Feature_Gate {
    public static function enabled( $feature, $course_id = 0 ): bool { return true; }
}
final class IARF_LMS_Access_Policy {
    public static function is_network_member( $user_id ): bool { return true; }
    /** No site filter is registered here, so nobody is refused. */
    public static function learner_view_refusal( $course_id, $user_id ) { return null; }
}
final class IARF_LMS_Learning_Rollup_Service {
    public static function enqueue( ...$args ): void {}
}

final class Playing_Budget_DB {
    public string $prefix = 'wp_';
    public function query( string $sql ) { return 1; }
    public function get_var( $sql ) { return null; }
    public function prepare( string $query, ...$args ): string { return $query; }
}
$GLOBALS['wpdb'] = new Playing_Budget_DB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-event-service.php';

/** Keeps one learner's enrolment, events and media progress in memory, and the time of the last stored event. */
final class Playing_Budget_Repository {
    public array $events = [];
    public array $progress = [];
    public function __construct( private array $enrollment, private ?string $last_received ) {}
    public function enrollment( $course_id, $user_id, $for_update = false ): array { return $this->enrollment; }
    public function event_by_session_sequence( $session_uuid, $sequence_no ) {
        foreach ( $this->events as $event ) {
            if ( $event['session_uuid'] === $session_uuid && $event['sequence_no'] === $sequence_no ) return $event;
        }
        return null;
    }
    public function insert_event( array $event ) { $this->events[] = $event; return [ 'duplicate' => false, 'id' => count( $this->events ) ]; }
    public function last_received_at( $enrollment_id ): ?string { return $this->last_received; }
    public function course_has_item( $course_id, $syllabus_id ): bool { return true; }
    public function published_media_track( $course_id, $track_id ): ?array { return null; }
    public function media_progress( $enrollment_id, $logical_media_key, $lock = false ) { return $this->progress[ $logical_media_key ] ?? null; }
    public function save_media_progress( $keys, $values ) {
        $key = $keys['logical_media_key'];
        $this->progress[ $key ] = array_merge( $this->progress[ $key ] ?? [], $values );
        return true;
    }
}

/** Unique seconds of media covered in the single progress row a batch wrote; zero when it wrote none. */
function playing_budget_covered( Playing_Budget_Repository $repository ): int {
    $row = reset( $repository->progress );
    return is_array( $row ) ? (int) ( $row['unique_covered_seconds'] ?? 0 ) : 0;
}

/** A heartbeat in view, playing at the given rate, that covers its own 80 seconds of media. */
function playing_budget_event( int $sequence, int $wall_ms, float $rate = 4.0 ): array {
    $start = 80000 * ( $sequence - 1 );
    return [
        'event_uuid' => sprintf( '00000000-0000-4000-8000-%012d', $sequence ),
        'event_version' => 1,
        'event_type' => 'heartbeat',
        'session_uuid' => '11111111-1111-4111-8111-111111111111',
        'sequence_no' => $sequence,
        'occurred_at' => gmdate( 'c' ),
        'syllabus_id' => 12,
        'logical_media_key' => 'track-1',
        'position_ms' => $start + 80000,
        'duration_ms' => 3600000,
        'range_start_ms' => $start,
        'range_end_ms' => $start + 80000,
        'wall_active_ms' => $wall_ms,
        'media_delta_ms' => 80000,
        'playback_rate' => $rate,
        'active_playback' => true,
        'document_visible' => true,
        'buffering' => false,
    ];
}

/** Runs one batch against a repository whose last stored event was received $seconds_ago (null: none yet). */
function playing_budget_batch( ?int $seconds_ago, array $events ): array {
    $last = null === $seconds_ago ? null : gmdate( 'Y-m-d H:i:s', time() - $seconds_ago );
    $repository = new Playing_Budget_Repository( [ 'id' => 5, 'user_id' => 7, 'course_id' => 41, 'status' => 'active' ], $last );
    $result = ( new IARF_LMS_Learning_Event_Service( $repository ) )->ingest( 41, 7, $events );
    playing_budget_assert( ! is_wp_error( $result ) && [] === $result['rejected'], 'the batch was refused: ' . ( is_wp_error( $result ) ? $result->get_error_message() : json_encode( $result['rejected'] ) ) );
    return [ $repository, $result ];
}

// Thirty seconds have passed since the last stored event: 150 seconds of playing time is the most the batch may claim.
$forged = [];
for ( $sequence = 1; $sequence <= 20; $sequence++ ) $forged[] = playing_budget_event( $sequence, 20000 );
[ $repository ] = playing_budget_batch( 30, $forged );
$claimed = array_sum( array_column( $repository->events, 'wall_active_ms' ) );
playing_budget_assert( $claimed <= 150000, "a batch claimed {$claimed} ms of playing time, but only 150000 ms may be claimed 30 seconds after the last stored event" );
$covered = playing_budget_covered( $repository );
playing_budget_assert( $covered >= 80 && $covered <= 600, "a batch covered {$covered} seconds of media, but 150 seconds of playing time at most four times speed is 600" );

// A heartbeat 20 seconds after the last stored event is within its allowance and keeps its whole range.
[ $repository ] = playing_budget_batch( 20, [ playing_budget_event( 1, 20000 ) ] );
playing_budget_assert( 20000 === ( $repository->events[0]['wall_active_ms'] ?? null ), 'a heartbeat within its allowance lost its playing time' );
playing_budget_assert( 80 === playing_budget_covered( $repository ), 'a heartbeat within its allowance lost its media range' );

// With no stored event yet, the grace alone applies: 120 seconds of playing time.
$first = [];
for ( $sequence = 1; $sequence <= 20; $sequence++ ) $first[] = playing_budget_event( $sequence, 20000 );
[ $repository ] = playing_budget_batch( null, $first );
$claimed = array_sum( array_column( $repository->events, 'wall_active_ms' ) );
playing_budget_assert( $claimed <= 120000, "a first batch claimed {$claimed} ms of playing time, but the grace is 120000 ms" );

// An event that is sent again is counted as a duplicate without being written; the same number with another id is refused.
$repository = new Playing_Budget_Repository( [ 'id' => 5, 'user_id' => 7, 'course_id' => 41, 'status' => 'active' ], null );
$service = new IARF_LMS_Learning_Event_Service( $repository );
$service->ingest( 41, 7, [ playing_budget_event( 1, 20000 ) ] );
$again = $service->ingest( 41, 7, [ playing_budget_event( 1, 20000 ), playing_budget_event( 2, 20000 ), [ 'event_uuid' => '00000000-0000-4000-8000-000000000099' ] + playing_budget_event( 1, 20000 ) ] );
playing_budget_assert( [ playing_budget_event( 1, 1 )['event_uuid'] ] === $again['duplicate'] && [ playing_budget_event( 2, 1 )['event_uuid'] ] === $again['accepted'], 'an event sent again was not counted as a duplicate beside the new one' );
playing_budget_assert( [ 'learning_event_sequence_conflict' ] === array_column( $again['rejected'], 'code' ), 'another event under a used number was not refused' );
playing_budget_assert( 2 === count( $repository->events ), 'an event sent again was written a second time' );

echo "LMS playing budget checks passed.\n";
