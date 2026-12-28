<?php

declare(strict_types=1);

// Playback while the course page is out of view counts towards media coverage, as playback in view
// does, but adds no active time. The same plausibility limits apply to both.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

function hidden_playback_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS hidden playback test failed: {$message}\n" );
        exit( 1 );
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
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
    function current_time( $type, $gmt = 0 ): string { return gmdate( 'Y-m-d H:i:s' ); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-event-service.php';

/** Keeps one learner's media progress rows in memory, as the repository does for an enrolment. */
final class Hidden_Playback_Repository {
    public array $rows = [];

    public function course_has_item( $course_id, $syllabus_id ): bool {
        return true;
    }

    public function published_media_track( $course_id, $track_id ): ?array {
        return null;
    }

    public function media_progress( $enrollment_id, $logical_media_key, $lock = false ) {
        return $this->rows[ $logical_media_key ] ?? null;
    }

    public function save_media_progress( $keys, $values ) {
        $key = $keys['logical_media_key'];
        $this->rows[ $key ] = array_merge( $this->rows[ $key ] ?? [], $values );
        return true;
    }
}

/** A quarter-minute of playing heartbeat, in view unless the case says otherwise. */
function hidden_playback_base( int $sequence ): array {
    return [
        'event_uuid' => sprintf( '00000000-0000-4000-8000-%012d', $sequence ),
        'event_version' => 1,
        'event_type' => 'heartbeat',
        'session_uuid' => '11111111-1111-4111-8111-111111111111',
        'sequence_no' => $sequence,
        'occurred_at' => gmdate( 'c' ),
        'position_ms' => 15000 * $sequence,
        'duration_ms' => 600000,
        'range_start_ms' => 15000 * ( $sequence - 1 ),
        'range_end_ms' => 15000 * $sequence,
        'wall_active_ms' => 15000,
        'media_delta_ms' => 15000,
        'playback_rate' => 1,
        'active_playback' => true,
        'document_visible' => true,
        'buffering' => false,
    ];
}

/** Ingests the events in order and returns the stored progress row of the one recording. */
function hidden_playback_apply( array $cases ): array {
    $repository = new Hidden_Playback_Repository();
    $service = new IARF_LMS_Learning_Event_Service( $repository );
    $normalise = new ReflectionMethod( IARF_LMS_Learning_Event_Service::class, 'normalize_event' );
    $apply = new ReflectionMethod( IARF_LMS_Learning_Event_Service::class, 'apply_media_event' );
    $enrollment = [ 'id' => 5, 'course_id' => 7, 'user_id' => 3 ];
    foreach ( $cases as $sequence => $overrides ) {
        $event = $overrides + hidden_playback_base( $sequence + 1 );
        $normalised = $normalise->invoke( $service, 7, $enrollment, $event );
        hidden_playback_assert( ! is_wp_error( $normalised ), 'the event is accepted' );
        $apply->invoke( $service, $enrollment, $normalised );
    }
    hidden_playback_assert( count( $repository->rows ) === 1, 'the playback is kept for one recording' );
    return array_values( $repository->rows )[0];
}

$in_view = hidden_playback_apply( [ [] ] );
$out_of_view = hidden_playback_apply( [ [ 'document_visible' => false ] ] );

hidden_playback_assert( $in_view['unique_covered_seconds'] > 0, 'playback in view is covered' );
hidden_playback_assert(
    $out_of_view['unique_covered_seconds'] === $in_view['unique_covered_seconds'],
    'playback out of view is covered as much as playback in view ('
    . $out_of_view['unique_covered_seconds'] . ' against ' . $in_view['unique_covered_seconds'] . ')'
);
hidden_playback_assert( $out_of_view['media_elapsed_seconds'] === 15, 'playback out of view counts as played media time' );

hidden_playback_assert( $in_view['active_seconds'] === 15, 'playback in view is active time' );
hidden_playback_assert( $out_of_view['active_seconds'] === 0, 'playback out of view adds no active time' );

// Out of view, a wait, a seek, a pause and a range longer than the plausible limit earn no coverage.
$cases = [
    'while buffering' => [ 'document_visible' => false, 'buffering' => true ],
    'after a seek' => [ 'document_visible' => false, 'event_type' => 'seek' ],
    'while paused' => [ 'document_visible' => false, 'active_playback' => false ],
    'over the plausible range' => [
        'document_visible' => false,
        'range_start_ms' => 0,
        'range_end_ms' => 60000,
        'position_ms' => 60000,
        'media_delta_ms' => 60000,
    ],
];
foreach ( $cases as $label => $overrides ) {
    $row = hidden_playback_apply( [ $overrides ] );
    hidden_playback_assert( (int) $row['unique_covered_seconds'] === 0, "playback {$label} out of view earns no coverage" );
    hidden_playback_assert( (int) $row['active_seconds'] === 0, "playback {$label} out of view adds no active time" );
}

echo "LMS hidden playback test passed\n";
