<?php

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['email_observability_options'] = [];
$GLOBALS['email_observability_hooks'] = [];

function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function __( $text, $domain = 'default' ) { return $text; }
function get_option( $key, $default = false ) { return $GLOBALS['email_observability_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = false ) { $GLOBALS['email_observability_options'][ $key ] = $value; return true; }
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['email_observability_hooks'][ $tag ][ $priority ][] = $callback; }
function do_action( $tag, ...$args ) {
    foreach ( $GLOBALS['email_observability_hooks'][ $tag ] ?? [] as $callbacks ) {
        foreach ( $callbacks as $callback ) call_user_func_array( $callback, $args );
    }
}
function apply_filters( $tag, $value ) { return $value; }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function esc_url( $value ) { return (string) $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;
        public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/';
foreach ( [
    'class-email-stream-registry.php',
    'class-email-identity.php',
    'class-email-identity-resolver.php',
    'class-outbound-email.php',
    'class-email-transport-result.php',
    'interface-email-transport.php',
    'class-email-event-recorder.php',
    'class-email-schema.php',
    'class-email-suppression-repository.php',
    'class-email-unsubscribe-token-store.php',
    'class-email-subscription-service.php',
    'class-email-delivery-service.php',
    'class-email-provider-event-service.php',
] as $file ) require_once $base . $file;
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';

function email_observability_assert( $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Email observability test failed: {$message}\n" ); exit( 1 ); }
}

$now = 1_750_000_000;
$clock = static function() use ( &$now ) { return $now; };
$events = [];
$recorder = new IARF_Email_Event_Recorder( $clock, $events );
IARF_Email_Event_Recorder::set_instance_for_tests( $recorder );

email_observability_assert( false === $recorder->record( [ 'stream' => 'digest', 'identity_key' => 'updates', 'outcome' => 'failed', 'recipient' => 'member@example.test' ] ), 'unknown recipient field is rejected' );
email_observability_assert( false === $recorder->record( [ 'stream' => 'digest', 'identity_key' => 'updates', 'outcome' => 'failed', 'provider_message_id' => str_repeat( 'a', 64 ) ] ), 'token-shaped provider IDs are rejected' );
email_observability_assert( false === $recorder->record( [ 'stream' => 'digest', 'identity_key' => 'updates', 'outcome' => 'failed', 'source_identity' => 'member@example.test' ] ), 'email-shaped source identities are rejected' );
$safe = $recorder->record( [ 'stream' => 'digest', 'identity_key' => 'updates', 'outcome' => 'failed', 'failure_code' => 'wp_mail_failed', 'failure_category' => 'transport', 'retryable' => true, 'source_identity' => 'digest-job-12', 'transport_key' => 'wp_mail', 'timestamp' => $now ] );
email_observability_assert( is_array( $safe ) && ! isset( $safe['recipient'] ) && $safe['source_identity'] === 'h:' . hash( 'sha256', 'digest-job-12' ), 'safe event is bounded and source identity is hashed' );
email_observability_assert( $recorder->snapshot()['counts']['digest']['failed'] === 1, 'aggregate snapshot counts failure by stream and outcome' );

class Email_Observability_Test_Transport implements IARF_Email_Transport {
    public $mode = 'accepted';
    public function key() { return 'test_transport'; }
    public function capabilities() { return [ 'provider_message_id' => false, 'delivery_events' => false ]; }
    public function send( IARF_Outbound_Email $email ) {
        if ( 'throw' === $this->mode ) throw new RuntimeException( 'raw transport failure must not be recorded' );
        if ( 'false' === $this->mode ) return false;
        return IARF_Email_Transport_Result::accepted();
    }
}

$transport = new Email_Observability_Test_Transport();
$delivery = new IARF_Email_Delivery_Service( $transport );
$identity = new IARF_Email_Identity( 'updates', 'Example Network', 'updates@example.test', '', 'updates.example.test' );
$email = static function( $stream = 'digest', $address = 'deliver@example.test' ) use ( $identity ) {
    return new IARF_Outbound_Email( [ 'stream' => $stream, 'to' => $address, 'subject' => 'Status', 'html' => '<p>Status</p>', 'identity' => $identity ] );
};
$accepted = $delivery->deliver( $email() );
email_observability_assert( $accepted->is_success() && ! $accepted->is_skipped(), 'central delivery records a submitted result' );
$transport->mode = 'false';
$failed = $delivery->deliver( $email() );
email_observability_assert( $failed->is_failure(), 'central delivery records transport rejection' );
$transport->mode = 'throw';
$exception = $delivery->deliver( $email() );
email_observability_assert( $exception->code() === 'transport_exception' && false === strpos( $exception->message(), 'raw transport failure' ), 'central delivery normalizes transport exceptions without exposing raw provider text' );
$invalid = $delivery->deliver( new IARF_Outbound_Email( [ 'stream' => 'digest', 'to' => "bad\n@example.test", 'subject' => 'Status', 'html' => '<p>Status</p>', 'identity' => $identity ] ) );
email_observability_assert( in_array( $invalid->code(), [ 'invalid_headers', 'invalid_recipient' ], true ), 'central delivery records normalization failures' );

$suppression_rows = [];
$suppression = new IARF_Email_Suppression_Repository( null, $suppression_rows, $clock );
$tokens = [];
$subscription = new IARF_Email_Subscription_Service( $suppression, new IARF_Email_Unsubscribe_Token_Store( null, $tokens, $clock ) );
IARF_Email_Subscription_Service::set_instance_for_tests( $subscription );
$suppression->add( 'suppressed@example.test', 'global_optional', 'manual', 'manual' );
$transport->mode = 'accepted';
$skipped = $delivery->deliver( $email( 'digest', 'suppressed@example.test' ) );
email_observability_assert( $skipped->is_skipped(), 'central delivery records a suppressed outcome' );
class Email_Observability_Failing_Subscription extends IARF_Email_Subscription_Service {
    public function prepare( $email ) { throw new RuntimeException( 'policy internals must not escape delivery' ); }
}
IARF_Email_Subscription_Service::set_instance_for_tests( new Email_Observability_Failing_Subscription( $suppression, new IARF_Email_Unsubscribe_Token_Store( null, $tokens, $clock ) ) );
$policy_exception = $delivery->deliver( $email() );
email_observability_assert( $policy_exception->code() === 'email_policy_exception' && $policy_exception->is_retryable(), 'central delivery records policy exceptions retryably' );
$outcomes = array_values( array_filter( $events, static function( $row ) { return isset( $row['outcome'] ); } ) );
email_observability_assert( count( $outcomes ) >= 5, 'attempted and terminal events are both bounded and observable' );
foreach ( $events as $event ) {
    email_observability_assert( ! preg_match( '/@/', json_encode( $event ) ), 'persisted/test event records contain no email address' );
}

final class Email_Observability_Test_Webhook_Repository implements IARF_Webhook_Event_Repository {
    public $rows = [];
    private $next = 1;
    public function insert_processing( array $row ) { foreach ( $this->rows as $existing ) if ( $existing['provider'] === $row['provider'] && $existing['event_key'] === $row['event_key'] ) return false; $row['id'] = $this->next++; $this->rows[ $row['id'] ] = $row; return $row['id']; }
    public function find( string $provider, string $event_key ) { foreach ( $this->rows as $row ) if ( $row['provider'] === $provider && $row['event_key'] === $event_key ) return $row; return null; }
    public function reclaim( int $id, int $now, int $lease_before ) { if ( ! isset( $this->rows[ $id ] ) ) return false; if ( $this->rows[ $id ]['processing_at'] >= $lease_before ) return false; $this->rows[ $id ]['processing_at'] = $now; $this->rows[ $id ]['state'] = 'processing'; $this->rows[ $id ]['attempts']++; return true; }
    public function finish( int $id, string $state, string $result_json, int $now ) { if ( ! isset( $this->rows[ $id ] ) ) return false; $this->rows[ $id ]['state'] = $state; $this->rows[ $id ]['result_json'] = $result_json; $this->rows[ $id ]['completed_at'] = $now; $this->rows[ $id ]['updated_at'] = $now; return true; }
    public function release( int $id, int $now ) { if ( ! isset( $this->rows[ $id ] ) ) return false; $this->rows[ $id ]['state'] = 'retryable'; $this->rows[ $id ]['updated_at'] = $now; return true; }
    public function claim_retryable( int $id, int $now ) { if ( ! isset( $this->rows[ $id ] ) || 'retryable' !== $this->rows[ $id ]['state'] ) return false; $this->rows[ $id ]['state'] = 'processing'; $this->rows[ $id ]['processing_at'] = $now; $this->rows[ $id ]['attempts']++; return true; }
    public function cleanup( int $before, int $limit ) { return 0; }
}

$webhook_repository = new Email_Observability_Test_Webhook_Repository();
$webhook_store = new IARF_Webhook_Event_Store( $webhook_repository, $clock );
$provider_service = new IARF_Email_Provider_Event_Service( $webhook_store, $suppression, $recorder, true, $clock );
$provider_event = [ 'provider' => 'mail_test', 'event_id' => 'evt-1', 'event_type' => 'complaint', 'recipient_email' => 'complaint@example.test', 'provider_message_id' => 'msg-1', 'occurred_at' => $now ];
$provider_result = $provider_service->apply( $provider_event );
email_observability_assert( is_array( $provider_result ) && $provider_result['suppression_applied'] === true, 'complaint applies optional suppression' );
$provider_suppression_events = array_values( array_filter( $events, static function( $row ) {
    return ( $row['stream'] ?? '' ) === 'provider' && ( $row['outcome'] ?? '' ) === 'complained';
} ) );
email_observability_assert( count( $provider_suppression_events ) === 1 && $provider_suppression_events[0]['failure_code'] === 'provider_complaint', 'complaint records a distinct sanitized provider outcome' );
$provider_replay = $provider_service->apply( $provider_event );
email_observability_assert( $provider_replay === $provider_result, 'provider replay returns the same generic result' );
email_observability_assert( count( array_filter( $events, static function( $row ) { return ( $row['stream'] ?? '' ) === 'provider' && ( $row['outcome'] ?? '' ) === 'complained'; } ) ) === 1, 'provider replay does not duplicate complaint metrics' );
$provider_conflict = $provider_service->apply( array_merge( $provider_event, [ 'recipient_email' => 'other@example.test' ] ) );
email_observability_assert( $provider_conflict instanceof WP_Error && $provider_conflict->get_error_code() === 'webhook_event_conflict', 'provider replay conflict is rejected' );
email_observability_assert( $suppression->check( 'complaint@example.test', 'digest' )['suppressed'] === true && $suppression->check( 'complaint@example.test', 'account' )['suppressed'] === false, 'complaint never suppresses mandatory mail' );

foreach ( [ 'delivered' => 'delivered', 'deferred' => 'deferred', 'failed' => 'failed' ] as $type => $operational ) {
    $operational_result = $provider_service->apply( [ 'provider' => 'mail_test', 'event_id' => 'evt-' . $type, 'event_type' => $type, 'recipient_email' => $type . '@example.test', 'occurred_at' => $now ] );
    email_observability_assert( is_array( $operational_result ) && $operational_result['operational_outcome'] === $operational, $type . ' records an operational result without suppression' );
}

$bounce = $provider_service->apply( [ 'provider' => 'mail_test', 'event_id' => 'evt-2', 'event_type' => 'hard_bounce', 'recipient_email' => 'complaint@example.test', 'occurred_at' => $now ] );
email_observability_assert( is_array( $bounce ) && $suppression->check( 'complaint@example.test', 'account' )['suppressed'] === true, 'hard bounce adds global suppression after complaint' );
email_observability_assert( count( array_filter( $events, static function( $row ) { return ( $row['failure_code'] ?? '' ) === 'provider_hard_bounce'; } ) ) === 1, 'hard bounce records a sanitized suppression outcome' );
$provider_counts = $recorder->snapshot()['counts']['provider'] ?? [];
email_observability_assert(
    ( $provider_counts['delivered'] ?? 0 ) === 1
        && ( $provider_counts['deferred'] ?? 0 ) === 1
        && ( $provider_counts['failed'] ?? 0 ) === 1
        && ( $provider_counts['complained'] ?? 0 ) === 1
        && ( $provider_counts['bounced'] ?? 0 ) === 1,
    'provider aggregate telemetry keeps delivery, deferral, failure, complaint, and bounce distinct from application submission'
);

$future_event = $provider_service->apply( [ 'provider' => 'mail_test', 'event_id' => 'evt-future', 'event_type' => 'failed', 'recipient_email' => 'future@example.test', 'occurred_at' => $now + DAY_IN_SECONDS + 1 ] );
email_observability_assert( $future_event instanceof WP_Error && $future_event->get_error_code() === 'invalid_email_provider_event', 'implausibly future provider timestamps are rejected before replay claims' );

$disabled = new IARF_Email_Provider_Event_Service( $webhook_store, $suppression, $recorder, false, $clock );
$disabled_result = $disabled->apply( $provider_event );
email_observability_assert( $disabled_result instanceof WP_Error && $disabled_result->get_error_code() === 'email_provider_events_disabled', 'disabled provider-event gate rejects without mutation' );

final class Email_Observability_Failing_Suppression { public function add_hash() { return false; } }
$retry_repository = new Email_Observability_Test_Webhook_Repository();
$retry_store = new IARF_Webhook_Event_Store( $retry_repository, $clock );
$retrying = new IARF_Email_Provider_Event_Service( $retry_store, new Email_Observability_Failing_Suppression(), $recorder, true, $clock );
$retry_event = [ 'provider' => 'mail_test', 'event_id' => 'evt-retry', 'event_type' => 'hard_bounce', 'recipient_email' => 'retry@example.test', 'occurred_at' => $now ];
$retry_failure = $retrying->apply( $retry_event );
email_observability_assert( $retry_failure instanceof WP_Error && $retry_failure->get_error_code() === 'email_provider_suppression_unavailable', 'provider application failure is retryable' );
$retry_success = ( new IARF_Email_Provider_Event_Service( $retry_store, $suppression, $recorder, true, $clock ) )->apply( $retry_event );
email_observability_assert( is_array( $retry_success ) && $retry_success['status'] === 'applied', 'released provider event can be retried' );

echo "Email observability test passed.\n";
