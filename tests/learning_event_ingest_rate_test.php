<?php

declare(strict_types=1);

// The route's own per-learner limit is the only limit on learning-event batches. A learner whose player
// sends a batch every few seconds is not refused by a second counter in the event service, and no counter
// is written for each batch.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

function learning_rate_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Learning event rate test failed: {$message}\n" );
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
    function current_time( $type, $gmt = 0 ): string { return gmdate( 'Y-m-d H:i:s' ); }
}
if ( ! function_exists( 'do_action' ) ) {
    function do_action( ...$args ): void {}
}

/** Transients as WordPress keeps them, with every write recorded. */
$GLOBALS['learning_rate_transients'] = [];
$GLOBALS['learning_rate_writes'] = [];
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( string $key ): mixed { return $GLOBALS['learning_rate_transients'][ $key ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( string $key, mixed $value, int $expiration = 0 ): bool {
        $GLOBALS['learning_rate_writes'][] = $key;
        $GLOBALS['learning_rate_transients'][ $key ] = $value;
        return true;
    }
}

/** A database that accepts every statement, as the event service only counts transaction results. */
$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_';
    public function query( string $sql ): int { return 1; }
    public function prepare( string $sql, ...$args ): string { return $sql; }
    public function get_row( $sql ): ?object { return null; }
    public function get_var( $sql ): ?string { return null; }
};

final class IARF_LMS_Access_Policy {
    public static function is_network_member( int $user_id ): bool { return $user_id > 0; }
    /** No site filter is registered here, so nobody is refused. */
    public static function learner_view_refusal( $course_id, $user_id ) { return null; }
}
final class IARF_LMS_Learning_Feature_Gate {
    public static function enabled( string $feature, int $course_id ): bool { return true; }
}
final class IARF_LMS_Learning_Rollup_Service {
    public static function enqueue( int $course_id, int $enrollment_id, int $user_id, array $dates ): void {}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-event-service.php';

/** An active enrolment and an event store that keeps no media progress, as for a plain player event. */
final class Learning_Rate_Repository {
    private ?string $last_received_at = null;
    public function enrollment( $course_id, $user_id, $lock = false ): array {
        return [ 'id' => 5, 'course_id' => (int) $course_id, 'user_id' => (int) $user_id, 'status' => 'active' ];
    }
    public function event_by_session_sequence( $session_uuid, $sequence_no ): ?array {
        return null;
    }
    public function last_received_at( $enrollment_id ): ?string {
        return $this->last_received_at;
    }
    public function insert_event( array $event ): array {
        $this->last_received_at = $event['received_at'];
        return [ 'duplicate' => false ];
    }
}

/** One plain player event; the sequence and the UUID change with the batch number. */
function learning_rate_batch( int $batch ): array {
    return [
        'event_uuid' => sprintf( '00000000-0000-4000-8000-%012d', $batch ),
        'event_version' => 1,
        'event_type' => 'player_ready',
        'session_uuid' => '11111111-1111-4111-8111-111111111111',
        'sequence_no' => $batch,
        'occurred_at' => gmdate( 'c' ),
    ];
}

$service = new IARF_LMS_Learning_Event_Service( new Learning_Rate_Repository() );
$refused = [];
$accepted = 0;
// One learner sends a batch every few seconds for a minute and a half: more than the old per-course count.
for ( $batch = 1; $batch <= 130; $batch++ ) {
    $result = $service->ingest( 7, 3, [ learning_rate_batch( $batch ) ] );
    if ( is_wp_error( $result ) ) {
        $refused[] = $batch . ':' . $result->get_error_code();
        continue;
    }
    $accepted += count( $result['accepted'] );
}

learning_rate_assert( [] === $refused, 'every batch of one learner is accepted (refused: ' . implode( ', ', $refused ) . ')' );
learning_rate_assert( 130 === $accepted, "every event is stored once ({$accepted} of 130)" );
learning_rate_assert( [] === $GLOBALS['learning_rate_writes'], 'no per-minute counter is written for a batch (' . count( $GLOBALS['learning_rate_writes'] ) . ' writes)' );

echo "Learning event rate test passed\n";
