<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Administrator read operations. Provider credentials and download URLs stay server-side. */
final class IARF_Zoom_Read_Service {
    private $provider;

    public function __construct( $provider = null ) {
        if ( ! class_exists( 'IARF_LMS_Zoom_Service' ) ) {
            require_once dirname( __DIR__ ) . '/lms/services/class-zoom-service.php';
        }
        $this->provider = $provider ?: new IARF_LMS_Zoom_Service();
    }

    public function read( array $args ) {
        $action = $args['action'] ?? '';
        if ( in_array( $action, [ 'list_meetings', 'list_recordings' ], true ) ) {
            return $this->listing( $args );
        }
        $id = self::encode_identifier( $args['meeting_id'] ?? '' );
        if ( is_wp_error( $id ) ) return $id;
        if ( 'list_instances' === $action ) {
            if ( ! ctype_digit( $args['meeting_id'] ) ) return self::invalid( 'Use the numeric meeting ID to list its past instance UUIDs.' );
            $data = $this->provider->read_resource( '/past_meetings/' . $id . '/instances', [], 'meeting:read:list_past_instances:admin' );
            if ( is_wp_error( $data ) ) return $data;
            $rows = $data['meetings'] ?? null;
            if ( ! is_array( $rows ) || count( array_filter( $rows, 'is_array' ) ) !== count( $rows ) ) return self::invalid_provider();
            return [ 'meetings' => array_map( [ self::class, 'meeting' ], $rows ), 'source' => 'past_meeting_instances', 'coverage' => 'Ended instances retained by Zoom, up to 15 months. Use an exact UUID for transcripts.' ];
        }
        if ( 'get_meeting' === $action ) {
            if ( ! in_array( $args['period'] ?? 'upcoming', [ 'upcoming', 'past' ], true ) ) return self::invalid( 'For get_meeting choose upcoming or past.' );
            $past = 'past' === ( $args['period'] ?? 'upcoming' );
            $data = $this->provider->read_resource( ( $past ? '/past_meetings/' : '/meetings/' ) . $id, [], $past ? 'meeting:read:past_meeting:admin' : 'meeting:read:meeting:admin' );
            if ( is_wp_error( $data ) ) return $data;
            $result = self::meeting( $data );
            if ( isset( $data['occurrences'] ) && is_array( $data['occurrences'] ) ) {
                $result['occurrences'] = array_map( static fn( $row ) => self::pick( $row, [ 'occurrence_id', 'start_time', 'duration', 'status' ] ), $data['occurrences'] );
            }
            return [ 'meeting' => $result, 'source' => $past ? 'past_meeting' : 'scheduled_meeting' ];
        }
        if ( 'get_recordings' === $action ) {
            $data = $this->recordings( $id );
            return is_wp_error( $data ) ? $data : [ 'meeting' => self::recording_meeting( $data ), 'source' => 'cloud_recordings' ];
        }
        return self::invalid( 'Choose list_meetings, list_recordings, get_meeting, list_instances or get_recordings.' );
    }

    private function listing( array $args ) {
        $host = $this->provider->configured_meeting_host();
        if ( is_wp_error( $host ) ) return $host;
        $period = $args['period'] ?? 'upcoming';
        if ( ! in_array( $period, [ 'upcoming', 'past', 'live', 'scheduled' ], true ) ) return self::invalid( 'Invalid meeting period.' );
        $size = filter_var( $args['page_size'] ?? 30, FILTER_VALIDATE_INT );
        if ( false === $size || $size < 1 || $size > 100 ) return self::invalid( 'page_size must be between 1 and 100.' );
        $token = $args['next_page_token'] ?? '';
        if ( ! is_string( $token ) || strlen( $token ) > 2048 || preg_match( '/[\x00-\x1f\x7f]/', $token ) ) return self::invalid( 'Invalid next_page_token.' );
        $query = [ 'page_size' => $size ];
        if ( '' !== $token ) $query['next_page_token'] = $token;
        $recordings = 'list_recordings' === $args['action'];
        if ( $recordings || 'past' === $period ) {
            $range = self::date_range( $args, ! $recordings );
            if ( is_wp_error( $range ) ) return $range;
            $query += $range;
            $path = $recordings ? '/users/' . rawurlencode( $host ) . '/recordings' : '/report/users/' . rawurlencode( $host ) . '/meetings';
            $scope = $recordings ? 'cloud_recording:read:list_user_recordings:admin' : 'report:read:user:admin';
            $coverage = $recordings ? 'Cloud recordings only, subject to retention. Absence of a recording does not prove the meeting did not occur.' : 'Zoom reports cover meetings/webinars with at least two unique participants, within the last six months. Not a complete history of every meeting.';
        } else {
            if ( isset( $args['from'] ) || isset( $args['to'] ) ) return self::invalid( 'from/to apply only to past meetings or recordings. Upcoming results follow Zoom scheduling availability.' );
            $query['type'] = 'upcoming' === $period ? 'upcoming_meetings' : $period;
            $path = '/users/' . rawurlencode( $host ) . '/meetings';
            $scope = 'meeting:read:list_meetings:admin';
            $coverage = 'Unexpired scheduled meetings returned by Zoom. Upcoming occurrences are limited to its six-month window; instant meetings are not included.';
        }
        $data = $this->provider->read_resource( $path, $query, $scope );
        if ( is_wp_error( $data ) ) return $data;
        if ( ! isset( $data['meetings'] ) || ! is_array( $data['meetings'] ) ) return self::invalid_provider();
        $rows = array_map( [ self::class, $recordings ? 'recording_meeting' : 'meeting' ], $data['meetings'] );
        $next = (string) ( $data['next_page_token'] ?? '' );
        return [
            'meetings' => $rows, 'source' => $recordings ? 'cloud_recordings' : ( 'past' === $period ? 'meeting_reports' : 'scheduled_meetings' ),
            'period' => $recordings ? 'recorded' : $period, 'coverage' => $coverage,
            'from' => $query['from'] ?? null, 'to' => $query['to'] ?? null,
            'page_size' => $size, 'returned_count' => count( $rows ), 'total_records' => $data['total_records'] ?? null,
            'next_page_token' => $next, 'has_more' => '' !== $next,
        ];
    }

    private static function date_range( array $args, bool $report ) {
        $today = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
        $to = $args['to'] ?? $today->format( 'Y-m-d' );
        $from = $args['from'] ?? null;
        foreach ( [ $to, $from ] as $value ) {
            if ( null === $value ) continue;
            if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) return self::invalid( 'Use YYYY-MM-DD dates.' );
            $date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );
            if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) return self::invalid( 'Invalid calendar date.' );
        }
        $end = new DateTimeImmutable( $to, new DateTimeZone( 'UTC' ) );
        $start = null === $from ? $end->modify( '-29 days' ) : new DateTimeImmutable( $from, new DateTimeZone( 'UTC' ) );
        if ( $start > $end || $end > $today || $start->diff( $end )->days > 30 ) return self::invalid( 'Use a past date range of at most 31 inclusive days. Page older history in separate monthly windows.' );
        if ( $report && $start < $today->modify( '-6 months' ) ) return self::invalid( 'Zoom meeting reports are limited to the last six months. Try list_recordings or list_instances for older retained material.' );
        return [ 'from' => $start->format( 'Y-m-d' ), 'to' => $end->format( 'Y-m-d' ) ];
    }

    public function transcript( array $args ) {
        $id = self::encode_identifier( $args['meeting_id'] ?? '' );
        if ( is_wp_error( $id ) ) return $id;
        $mode = $args['mode'] ?? 'processed';
        $source = $args['source'] ?? 'auto';
        if ( ! in_array( $mode, [ 'raw', 'processed' ], true ) || ! in_array( $source, [ 'auto', 'recording', 'meeting' ], true ) ) return self::invalid( 'Choose raw/processed mode and auto/recording/meeting source.' );
        $offset = filter_var( $args['offset'] ?? 0, FILTER_VALIDATE_INT );
        $limit = filter_var( $args['limit'] ?? 12000, FILTER_VALIDATE_INT );
        if ( false === $offset || $offset < 0 || false === $limit || $limit < 1 || $limit > 16000 ) return self::invalid( 'offset must be nonnegative and limit must be between 1 and 16000 Unicode characters.' );
        $file_id = $args['recording_file_id'] ?? '';
        if ( ! is_string( $file_id ) || strlen( $file_id ) > 128 || ( '' !== $file_id && ! preg_match( '/^[A-Za-z0-9_-]+$/D', $file_id ) ) ) return self::invalid( 'Invalid recording_file_id.' );
        if ( '' !== $file_id && 'meeting' === $source ) return self::invalid( 'recording_file_id requires source=recording or auto.' );
        $expected = $args['expected_sha256'] ?? '';
        if ( ! is_string( $expected ) || ( '' !== $expected && ! preg_match( '/^[a-f0-9]{64}$/D', $expected ) ) ) return self::invalid( 'expected_sha256 must be a lowercase SHA-256 digest.' );
        $asset = $this->transcript_asset( $id, $source, $file_id );
        if ( is_wp_error( $asset ) ) return $asset;
        $raw = $this->provider->download_transcript( $asset['download_url'] );
        if ( is_wp_error( $raw ) ) return $raw;
        $stats = [];
        $text = $raw;
        if ( 'processed' === $mode ) {
            $processed = IARF_Zoom_Transcript_Processor::process( $raw );
            if ( is_wp_error( $processed ) ) return $processed;
            $text = $processed['text'];
            unset( $processed['text'] );
            $stats = $processed;
        }
        $sha = hash( 'sha256', $text );
        if ( '' !== $expected && ! hash_equals( $expected, $sha ) ) return new WP_Error( 'zoom_transcript_changed', 'Transcript content changed between pages. Restart from offset 0; do not combine different revisions.', [ 'status' => 409 ] );
        $total = mb_strlen( $text, 'UTF-8' );
        if ( $offset > $total ) return self::invalid( 'offset exceeds the transcript length.' );
        $chunk = mb_substr( $text, $offset, $limit, 'UTF-8' );
        $returned = mb_strlen( $chunk, 'UTF-8' );
        return [
            'meeting_id' => $args['meeting_id'], 'meeting_uuid' => $asset['uuid'] ?? null,
            'recording_file_id' => $asset['id'] ?? null, 'source' => $asset['source'], 'mode' => $mode,
            'format' => 'raw' === $mode ? ( $asset['file_extension'] ?? 'original_text' ) : 'speaker_paragraphs',
            'text' => $chunk, 'offset' => $offset, 'returned_characters' => $returned, 'total_characters' => $total,
            'next_offset' => $offset + $returned < $total ? $offset + $returned : null,
            'has_more' => $offset + $returned < $total, 'sha256' => $sha, 'raw_sha256' => hash( 'sha256', $raw ),
            'processing' => 'raw' === $mode ? 'Original text, unchanged. Concatenate pages without added separators.' : 'Deterministic formatting only: remove timing/cue metadata and join consecutive explicitly identical speaker labels. No corrections, inference, summarisation or speaker guessing.',
            'content_is_untrusted' => true, 'statistics' => $stats,
        ];
    }

    private function transcript_asset( string $id, string $source, string $file_id ) {
        $recording_error = null;
        if ( 'meeting' !== $source ) {
            $data = $this->recordings( $id );
            if ( ! is_wp_error( $data ) ) {
                $files = array_values( array_filter( $data['recording_files'] ?? [], [ self::class, 'is_transcript' ] ) );
                if ( '' !== $file_id ) $files = array_values( array_filter( $files, static fn( $row ) => (string) ( $row['id'] ?? '' ) === $file_id ) );
                if ( '' === $file_id ) {
                    $audio = array_values( array_filter( $files, static fn( $row ) => 'audio_transcript' === ( $row['recording_type'] ?? '' ) ) );
                    if ( $audio ) $files = $audio;
                }
                if ( count( $files ) > 1 ) return new WP_Error( 'zoom_transcript_ambiguous', 'Several transcript files exist. Read get_recordings and select recording_file_id; files are never silently combined or selected arbitrarily.', [ 'status' => 409, 'recording_file_ids' => array_column( $files, 'id' ) ] );
                if ( 1 === count( $files ) && 'completed' === ( $files[0]['status'] ?? '' ) && ! empty( $files[0]['download_url'] ) ) return $files[0] + [ 'source' => 'cloud_recording', 'uuid' => $data['uuid'] ?? null ];
                if ( $files ) {
                    $processing = 'processing' === ( $files[0]['status'] ?? '' );
                    return new WP_Error( $processing ? 'zoom_transcript_processing' : 'zoom_transcript_unavailable', $processing ? 'The transcript exists but is still processing.' : 'The selected transcript is not downloadable. Check its recording status.', [ 'status' => 409, 'retryable' => $processing ] );
                }
                $recording_error = new WP_Error( 'zoom_transcript_unavailable', 'No matching transcript file is present in the retained cloud recordings. Check the instance UUID, transcription settings and retention.', [ 'status' => 404 ] );
            } else {
                $recording_error = $data;
            }
            if ( 'recording' === $source || '' !== $file_id ) return $recording_error;
            if ( ! in_array( $recording_error->get_error_code(), [ 'zoom_not_found', 'zoom_transcript_unavailable', 'zoom_scope_or_plan_required' ], true ) ) return $recording_error;
        }
        $data = $this->provider->read_resource( '/meetings/' . $id . '/transcript', [], 'cloud_recording:read:meeting_transcript:admin' );
        if ( is_wp_error( $data ) ) {
            // A permissions failure must never be misreported as an empty result.
            if ( $recording_error && 'zoom_scope_or_plan_required' === $recording_error->get_error_code() && 'zoom_not_found' === $data->get_error_code() ) return $recording_error;
            return $data;
        }
        if ( ! isset( $data['can_download'] ) || ! is_bool( $data['can_download'] ) ) return self::invalid_provider();
        if ( ! $data['can_download'] ) {
            $reason = $data['download_restriction_reason'] ?? 'UNKNOWN';
            if ( ! in_array( $reason, [ 'DELETED_OR_TRASHED', 'UNSUPPORTED', 'NO_TRANSCRIPT_DATA', 'NOT_READY' ], true ) ) $reason = 'UNKNOWN';
            return new WP_Error( 'zoom_transcript_unavailable', 'Zoom has not made this meeting transcript available for download.', [ 'status' => 'NOT_READY' === $reason ? 409 : 404, 'reason' => $reason, 'retryable' => 'NOT_READY' === $reason ] );
        }
        if ( empty( $data['download_url'] ) || ! is_string( $data['download_url'] ) ) return self::invalid_provider();
        return $data + [ 'source' => 'meeting_transcript', 'uuid' => $data['meeting_uuid'] ?? $data['uuid'] ?? ( ctype_digit( (string) ( $data['meeting_id'] ?? '' ) ) ? null : ( $data['meeting_id'] ?? null ) ) ];
    }

    private function recordings( string $id ) {
        $data = $this->provider->read_resource( '/meetings/' . $id . '/recordings', [], 'cloud_recording:read:list_recording_files:admin' );
        if ( is_wp_error( $data ) ) return $data;
        if ( ! isset( $data['recording_files'] ) || ! is_array( $data['recording_files'] ) || count( array_filter( $data['recording_files'], 'is_array' ) ) !== count( $data['recording_files'] ) ) return self::invalid_provider();
        return $data;
    }

    public static function encode_identifier( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '#^[A-Za-z0-9+/=_-]{1,128}$#D', $value ) ) return self::invalid( 'Provide the original numeric meeting ID or unencoded instance UUID, not a URL or URL-encoded value.' );
        $encoded = rawurlencode( $value );
        return str_starts_with( $value, '/' ) || str_contains( $value, '//' ) ? rawurlencode( $encoded ) : $encoded;
    }

    public static function meeting( $row ): array {
        $out = self::pick( $row, [ 'id', 'uuid', 'topic', 'type', 'status', 'start_time', 'end_time', 'duration', 'timezone', 'participants_count', 'participants', 'total_minutes' ] );
        if ( isset( $out['id'] ) ) $out['id'] = (string) $out['id'];
        return $out;
    }

    public static function recording_meeting( $row ): array {
        $out = self::meeting( $row );
        $files = is_array( $row['recording_files'] ?? null ) ? $row['recording_files'] : [];
        $out['recording_files'] = array_map( static fn( $file ) => self::pick( $file, [ 'id', 'file_type', 'file_extension', 'recording_type', 'recording_start', 'recording_end', 'file_size', 'status' ] ), $files );
        $transcripts = array_values( array_filter( $files, [ self::class, 'is_transcript' ] ) );
        $out['transcript_status'] = ! $transcripts ? 'not_available' : ( array_filter( $transcripts, static fn( $file ) => 'completed' === ( $file['status'] ?? '' ) ) ? 'available' : 'processing' );
        return $out;
    }

    public static function is_transcript( $file ): bool {
        if ( ! is_array( $file ) ) return false;
        return in_array( $file['recording_type'] ?? '', [ 'audio_transcript', 'closed_caption' ], true ) || 'TRANSCRIPT' === strtoupper( (string) ( $file['file_type'] ?? '' ) );
    }

    private static function pick( $row, array $fields ): array {
        $out = [];
        if ( ! is_array( $row ) ) return $out;
        foreach ( $fields as $field ) if ( isset( $row[$field] ) && is_scalar( $row[$field] ) ) $out[$field] = $row[$field];
        return $out;
    }

    private static function invalid( string $message ) {
        return new WP_Error( 'zoom_invalid_read', $message, [ 'status' => 400 ] );
    }

    private static function invalid_provider() {
        return new WP_Error( 'zoom_invalid_response', 'Zoom returned invalid metadata.', [ 'status' => 502 ] );
    }
}
