<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Idempotent, bounded ingestion of learner evidence.
 *
 * Browser data is treated as evidence rather than proof of attention. Active
 * time and coverage are server-clamped before they enter current read models.
 */
final class IARF_LMS_Learning_Event_Service {
    private const EVENT_TYPES = [
        'player_ready', 'play', 'pause', 'buffer_start', 'buffer_end',
        'heartbeat', 'seek', 'ended', 'track_change', 'page_hidden',
        'item_opened', 'item_completed',
    ];
    private const MAX_BATCH = 20;
    private const MAX_BODY_BYTES = 65536;
    private const MAX_HEARTBEAT_MS = 20000;
    private const MAX_MEDIA_DURATION_MS = 86400000;
    private const BUCKET_SECONDS = 5;
    /** Playing time an enrolment may claim beyond the time that has passed since its last stored event. */
    private const PLAYING_GRACE_MS = 120000;

    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new IARF_LMS_Learning_Repository();
    }

    public function ingest( $course_id, $user_id, array $events ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_events', $course_id ) ) {
            return new WP_Error( 'learning_events_disabled', 'Learning event capture is not enabled for this item.', [ 'status' => 404 ] );
        }
        if ( count( $events ) < 1 || count( $events ) > self::MAX_BATCH ) {
            return new WP_Error( 'invalid_learning_event_batch', 'Send between 1 and 20 learning events.', [ 'status' => 400 ] );
        }
        $encoded = wp_json_encode( $events );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_BODY_BYTES ) {
            return new WP_Error( 'learning_event_batch_too_large', 'The learning event batch exceeds 64 KiB.', [ 'status' => 413 ] );
        }
        if ( ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return new WP_Error( 'learning_events_forbidden', 'An approved Network account is required.', [ 'status' => 403 ] );
        }
        // These events count as progress in the course, so a person the site refuses the course's content records none. Asked before any write.
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) return $refusal;

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'learning_events_unavailable', 'Learning event capture is temporarily unavailable.', [ 'status' => 503 ] );
        }
        $enrollment = $this->repository->enrollment( $course_id, $user_id, true );
        if ( ! $enrollment || ! in_array( (string) $enrollment['status'], [ 'active', 'completed' ], true ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'not_enrolled', 'You must be enrolled before learning activity can be recorded.', [ 'status' => 403 ] );
        }

        $accepted = [];
        $duplicates = [];
        $rejected = [];
        $rollup_dates = [];
        $playing_ms = $this->playing_allowance_ms( $enrollment );
        try {
            foreach ( array_values( $events ) as $index => $raw_event ) {
                $normalized = $this->normalize_event( $course_id, $enrollment, (array) $raw_event, $playing_ms );
                if ( is_wp_error( $normalized ) ) {
                    $rejected[] = [
                        'index' => $index,
                        'event_uuid' => sanitize_text_field( (string) ( $raw_event['event_uuid'] ?? '' ) ),
                        'code' => $normalized->get_error_code(),
                        'message' => $normalized->get_error_message(),
                    ];
                    continue;
                }
                $played_ms = (int) $normalized['played_wall_ms'];
                unset( $normalized['played_wall_ms'] );
                $existing_sequence = $this->repository->event_by_session_sequence( $normalized['session_uuid'], $normalized['sequence_no'] );
                if ( $existing_sequence && (string) $existing_sequence['event_uuid'] !== (string) $normalized['event_uuid'] ) {
                    $rejected[] = [
                        'index' => $index,
                        'event_uuid' => $normalized['event_uuid'],
                        'code' => 'learning_event_sequence_conflict',
                        'message' => 'This player sequence number was already used by a different event.',
                    ];
                    continue;
                }
                // The player sends an event again when it did not see the answer. Storing it would only fill the error log.
                if ( $existing_sequence ) {
                    $duplicates[] = $normalized['event_uuid'];
                    continue;
                }
                $stored = $this->repository->insert_event( $normalized );
                if ( is_wp_error( $stored ) ) throw new RuntimeException( $stored->get_error_message() );
                if ( ! empty( $stored['duplicate'] ) ) {
                    $duplicates[] = $normalized['event_uuid'];
                    continue;
                }
                $accepted[] = $normalized['event_uuid'];
                $playing_ms -= $played_ms;
                $rollup_dates[ substr( $normalized['occurred_at'], 0, 10 ) ] = true;
                $media_result = $this->apply_media_event( $enrollment, $normalized );
                if ( is_wp_error( $media_result ) ) throw new RuntimeException( $media_result->get_error_message() );
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit learning events.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'learning_event_batch_failed', $error->getMessage(), [ 'status' => 500 ] );
        }

        if ( $accepted ) {
            IARF_LMS_Learning_Rollup_Service::enqueue( $course_id, (int) $enrollment['id'], (int) $enrollment['user_id'], array_keys( $rollup_dates ) );
            /**
             * Fires after new learning events from a course player have been stored. It does not fire when a batch
             * holds only duplicate or rejected events.
             */
            do_action( 'iarf_lms_learning_events_recorded', $course_id, (int) $enrollment['id'], $accepted );
        }
        return [
            'accepted' => $accepted,
            'duplicate' => $duplicates,
            'rejected' => $rejected,
            'server_time' => gmdate( 'c' ),
        ];
    }

    private function normalize_event( $course_id, array $enrollment, array $event, ?int $playing_allowance_ms = null ) {
        global $wpdb;
        $event_uuid = strtolower( trim( (string) ( $event['event_uuid'] ?? '' ) ) );
        $session_uuid = strtolower( trim( (string) ( $event['session_uuid'] ?? '' ) ) );
        if ( ! $this->is_uuid( $event_uuid ) || ! $this->is_uuid( $session_uuid ) ) {
            return new WP_Error( 'invalid_learning_event_uuid', 'Event and player-session UUIDs are required.' );
        }
        if ( 1 !== (int) ( $event['event_version'] ?? 1 ) ) {
            return new WP_Error( 'unsupported_learning_event_version', 'Only learning event version 1 is supported.' );
        }
        $event_type = sanitize_key( (string) ( $event['event_type'] ?? '' ) );
        if ( ! in_array( $event_type, self::EVENT_TYPES, true ) ) {
            return new WP_Error( 'invalid_learning_event_type', 'Unknown learning event type.' );
        }
        $sequence_no = (int) ( $event['sequence_no'] ?? 0 );
        if ( $sequence_no < 1 ) return new WP_Error( 'invalid_learning_event_sequence', 'sequence_no must be positive.' );

        $occurred = $this->normalize_occurred_at( $event['occurred_at'] ?? '' );
        if ( is_wp_error( $occurred ) ) return $occurred;
        $syllabus_id = absint( $event['syllabus_id'] ?? 0 );
        if ( $syllabus_id ) {
            if ( ! $this->repository->course_has_item( $course_id, $syllabus_id ) ) return new WP_Error( 'learning_event_item_mismatch', 'The syllabus item does not belong to this course.' );
        }

        $media_track_id = absint( $event['media_track_id'] ?? 0 );
        $timeline_group = sanitize_key( (string) ( $event['timeline_group'] ?? 'default' ) ) ?: 'default';
        if ( $media_track_id ) {
            $track = $wpdb->get_row( $wpdb->prepare(
                "SELECT id,entity_type,entity_id,timeline_group FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE id = %d AND course_id = %d",
                $media_track_id,
                $course_id
            ), ARRAY_A );
            // A recording deleted in the draft plays on in the published version.
            if ( ! $track ) $track = $this->repository->published_media_track( $course_id, $media_track_id );
            if ( ! $track ) return new WP_Error( 'learning_event_media_mismatch', 'The media track does not belong to this course.' );
            $timeline_group = sanitize_key( (string) $track['timeline_group'] ) ?: 'default';
            if ( 'syllabus' === (string) $track['entity_type'] ) {
                if ( $syllabus_id && $syllabus_id !== (int) $track['entity_id'] ) return new WP_Error( 'learning_event_media_item_mismatch', 'The media track and syllabus item do not match.' );
                $syllabus_id = (int) $track['entity_id'];
            }
        }

        $assessment_id = absint( $event['assessment_id'] ?? 0 );
        $placement_id = absint( $event['assessment_placement_id'] ?? 0 );
        $attempt_id = absint( $event['attempt_id'] ?? 0 );
        if ( $assessment_id ) {
            $owned = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessments WHERE id = %d AND course_id = %d",
                $assessment_id,
                $course_id
            ) );
            if ( ! $owned ) return new WP_Error( 'learning_event_assessment_mismatch', 'The assessment does not belong to this course.' );
        }
        if ( $placement_id ) {
            $placement = $wpdb->get_row( $wpdb->prepare(
                "SELECT assessment_id FROM {$wpdb->prefix}iarf_lms_assessment_placements WHERE id = %d AND course_id = %d",
                $placement_id,
                $course_id
            ), ARRAY_A );
            if ( ! $placement || ( $assessment_id && $assessment_id !== (int) $placement['assessment_id'] ) ) {
                return new WP_Error( 'learning_event_placement_mismatch', 'The assessment placement does not belong to this course and assessment.' );
            }
            $assessment_id = (int) $placement['assessment_id'];
        }
        if ( $attempt_id ) {
            $attempt = $wpdb->get_row( $wpdb->prepare(
                "SELECT assessment_id,assessment_placement_id FROM {$wpdb->prefix}iarf_lms_assessment_attempts
                 WHERE id = %d AND course_id = %d AND enrollment_id = %d AND user_id = %d",
                $attempt_id,
                $course_id,
                (int) $enrollment['id'],
                (int) $enrollment['user_id']
            ), ARRAY_A );
            if ( ! $attempt || ( $assessment_id && $assessment_id !== (int) $attempt['assessment_id'] ) || ( $placement_id && $placement_id !== (int) $attempt['assessment_placement_id'] ) ) {
                return new WP_Error( 'learning_event_attempt_mismatch', 'The attempt does not belong to this learner, course, and placement.' );
            }
            $assessment_id = (int) $attempt['assessment_id'];
            $placement_id = (int) $attempt['assessment_placement_id'];
        }

        $has_media = $media_track_id || $syllabus_id || array_key_exists( 'position_ms', $event );
        $logical_media_key = $has_media
            ? substr( "course-{$course_id}:syllabus-{$syllabus_id}:timeline-{$timeline_group}", 0, 128 )
            : '';
        $duration_ms = min( self::MAX_MEDIA_DURATION_MS, max( 0, (int) ( $event['duration_ms'] ?? 0 ) ) );
        $position_ms = min( $duration_ms ?: self::MAX_MEDIA_DURATION_MS, max( 0, (int) ( $event['position_ms'] ?? 0 ) ) );
        $range_start_ms = min( $duration_ms ?: self::MAX_MEDIA_DURATION_MS, max( 0, (int) ( $event['range_start_ms'] ?? $position_ms ) ) );
        $range_end_ms = min( $duration_ms ?: self::MAX_MEDIA_DURATION_MS, max( 0, (int) ( $event['range_end_ms'] ?? $position_ms ) ) );
        $playback_rate = max( 0.25, min( 4.0, (float) ( $event['playback_rate'] ?? 1 ) ) );
        // Playback counts as coverage whether or not the page was in view. Only time in view is
        // active time, so wall_active_ms stays zero for playback that happened out of view.
        $played = ! empty( $event['active_playback'] )
            && empty( $event['buffering'] )
            && in_array( $event_type, [ 'heartbeat', 'pause', 'ended', 'page_hidden' ], true );
        $in_view = $played && ! empty( $event['document_visible'] );
        $wall_ms = $played ? min( self::MAX_HEARTBEAT_MS, max( 0, (int) ( $event['wall_active_ms'] ?? 0 ) ) ) : 0;
        if ( null !== $playing_allowance_ms ) $wall_ms = min( $wall_ms, max( 0, $playing_allowance_ms ) );
        $wall_active_ms = $in_view ? $wall_ms : 0;
        $plausible_media_ms = (int) min( self::MAX_HEARTBEAT_MS * 4, ( $wall_ms * $playback_rate ) + 2000 );
        $media_delta_ms = $played ? min( $plausible_media_ms, max( 0, (int) ( $event['media_delta_ms'] ?? 0 ) ) ) : 0;
        if ( $range_end_ms < $range_start_ms || ( $range_end_ms - $range_start_ms ) > $plausible_media_ms ) {
            $range_start_ms = $position_ms;
            $range_end_ms = $position_ms;
        }
        if ( 'seek' === $event_type ) {
            $wall_active_ms = 0;
            $media_delta_ms = 0;
            $range_start_ms = $position_ms;
            $range_end_ms = $position_ms;
        }

        $payload = [
            'playback_rate' => $playback_rate,
            'document_visible' => ! empty( $event['document_visible'] ),
            'active_playback' => $played,
            'buffering' => ! empty( $event['buffering'] ),
            'language' => sanitize_text_field( (string) ( $event['language'] ?? '' ) ),
            'provider' => sanitize_key( (string) ( $event['provider'] ?? '' ) ),
            'timeline_group' => $timeline_group,
        ];

        return [
            'event_uuid' => $event_uuid,
            'event_version' => 1,
            'event_type' => $event_type,
            'course_id' => $course_id,
            'enrollment_id' => (int) $enrollment['id'],
            'user_id' => (int) $enrollment['user_id'],
            'syllabus_id' => $syllabus_id,
            'logical_media_key' => $logical_media_key,
            'media_track_id' => $media_track_id,
            'assessment_id' => $assessment_id,
            'assessment_placement_id' => $placement_id,
            'attempt_id' => $attempt_id,
            'session_uuid' => $session_uuid,
            'sequence_no' => $sequence_no,
            'occurred_at' => $occurred,
            'received_at' => current_time( 'mysql', true ),
            'wall_active_ms' => $wall_active_ms,
            'media_delta_ms' => $media_delta_ms,
            'position_ms' => $position_ms,
            'duration_ms' => $duration_ms,
            'range_start_ms' => $range_start_ms,
            'range_end_ms' => $range_end_ms,
            'payload' => wp_json_encode( $payload ),
            'played_wall_ms' => $wall_ms,
        ];
    }

    /** Playing time an enrolment may claim now: the time since its last stored event, plus a grace. */
    private function playing_allowance_ms( array $enrollment ): int {
        $last = $this->repository->last_received_at( (int) $enrollment['id'] );
        $since = null === $last ? time() : strtotime( $last . ' UTC' );
        if ( false === $since ) $since = time();
        return max( 0, time() - $since ) * 1000 + self::PLAYING_GRACE_MS;
    }

    private function apply_media_event( array $enrollment, array $event ) {
        if ( empty( $event['logical_media_key'] ) || empty( $event['duration_ms'] ) ) return true;
        $existing = $this->repository->media_progress( $enrollment['id'], $event['logical_media_key'], true );
        $duration_seconds = max(
            1,
            (int) ceil( $event['duration_ms'] / 1000 ),
            (int) ( $existing['duration_seconds'] ?? 0 )
        );
        $bits = $existing ? (string) ( $existing['coverage_bits'] ?? '' ) : '';
        if ( $event['range_end_ms'] > $event['range_start_ms'] && $event['media_delta_ms'] > 0 ) {
            $bits = $this->apply_coverage_range( $bits, $event['range_start_ms'], $event['range_end_ms'], $duration_seconds );
        }
        $unique_seconds = min( $duration_seconds, $this->count_bits( $bits ) * self::BUCKET_SECONDS );
        $active_seconds = (int) ( $existing['active_seconds'] ?? 0 ) + (int) floor( $event['wall_active_ms'] / 1000 );
        $elapsed_seconds = (int) ( $existing['media_elapsed_seconds'] ?? 0 ) + (int) floor( $event['media_delta_ms'] / 1000 );
        $first_played_at = $existing['first_played_at'] ?? null;
        if ( ! $first_played_at && in_array( $event['event_type'], [ 'play', 'heartbeat' ], true ) ) $first_played_at = $event['occurred_at'];
        return $this->repository->save_media_progress( [
            'enrollment_id' => (int) $enrollment['id'],
            'course_id' => (int) $enrollment['course_id'],
            'user_id' => (int) $enrollment['user_id'],
            'syllabus_id' => (int) $event['syllabus_id'],
            'logical_media_key' => (string) $event['logical_media_key'],
        ], [
            'active_seconds' => $active_seconds,
            'media_elapsed_seconds' => $elapsed_seconds,
            'unique_covered_seconds' => $unique_seconds,
            'duration_seconds' => $duration_seconds,
            'coverage_percent' => number_format( min( 100, ( $unique_seconds / $duration_seconds ) * 100 ), 4, '.', '' ),
            'last_position_seconds' => (int) floor( $event['position_ms'] / 1000 ),
            'coverage_bits' => $bits,
            'coverage_bucket_seconds' => self::BUCKET_SECONDS,
            'first_played_at' => $first_played_at,
            'last_played_at' => $event['occurred_at'],
            'calculation_version' => 1,
        ] );
    }

    private function apply_coverage_range( $bits, $start_ms, $end_ms, $duration_seconds ) {
        $bucket_count = (int) ceil( $duration_seconds / self::BUCKET_SECONDS );
        $byte_count = (int) ceil( $bucket_count / 8 );
        $bits = str_pad( substr( (string) $bits, 0, $byte_count ), $byte_count, "\0" );
        $first = max( 0, (int) floor( $start_ms / ( self::BUCKET_SECONDS * 1000 ) ) );
        $last = min( $bucket_count - 1, max( $first, (int) ceil( $end_ms / ( self::BUCKET_SECONDS * 1000 ) ) - 1 ) );
        for ( $bucket = $first; $bucket <= $last; $bucket++ ) {
            $byte_index = intdiv( $bucket, 8 );
            $bit_index = $bucket % 8;
            $bits[ $byte_index ] = chr( ord( $bits[ $byte_index ] ) | ( 1 << $bit_index ) );
        }
        return $bits;
    }

    private function count_bits( $bits ) {
        $count = 0;
        foreach ( unpack( 'C*', (string) $bits ) ?: [] as $byte ) {
            while ( $byte ) {
                $count += $byte & 1;
                $byte >>= 1;
            }
        }
        return $count;
    }

    private function normalize_occurred_at( $value ) {
        try {
            $date = new DateTimeImmutable( (string) $value );
            $now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
            $skew = abs( $date->getTimestamp() - $now->getTimestamp() );
            if ( $skew > DAY_IN_SECONDS ) throw new RuntimeException( 'clock skew' );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Throwable $error ) {
            return new WP_Error( 'invalid_learning_event_time', 'occurred_at must be a valid instant within 24 hours of server time.' );
        }
    }

    private function is_uuid( $value ) {
        return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', (string) $value );
    }
}
