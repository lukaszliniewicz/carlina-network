<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Apply already-authenticated, provider-neutral delivery events.
 *
 * Provider adapters are intentionally outside this class.  They must verify
 * signatures and normalize their payload before calling apply().  This
 * service only validates the normalized contract, claims the shared replay
 * ledger, and applies the narrowly-defined suppression effects.
 */
final class IARF_Email_Provider_Event_Service {
    const EVENT_TYPES = [ 'hard_bounce', 'complaint', 'delivered', 'deferred', 'failed' ];
    // Provider adapters name their normalized contract, not an upstream API.
    // `mail_test` is retained solely for isolated contract fixtures.
    const PROVIDERS = [ 'google_workspace_dsn', 'mail_test' ];
    // Provider feedback may be delayed, but accepting indefinitely old events
    // would allow a stale replay to create a new suppression after retention
    // data and operator intent have moved on.
    const MAX_EVENT_AGE_SECONDS = 2592000;

    private $events;
    private $suppressions;
    private $recorder;
    private $enabled;
    private $clock;

    public function __construct( $events = null, $suppressions = null, $recorder = null, $enabled = null, $clock = null ) {
        $this->events = $events ?: ( $GLOBALS['iarf_webhook_event_store'] ?? null );
        $this->suppressions = $suppressions ?: new IARF_Email_Suppression_Repository();
        $this->recorder = $recorder ?: IARF_Email_Event_Recorder::instance();
        $this->enabled = null === $enabled ? self::enabled() : (bool) $enabled;
        $this->clock = is_callable( $clock ) ? $clock : static function() { return time(); };
    }

    public static function enabled() {
        if ( defined( 'IARF_EMAIL_PROVIDER_EVENTS_ENABLED' ) ) return (bool) IARF_EMAIL_PROVIDER_EVENTS_ENABLED;
        /**
         * Switches on the handling of delivery reports from the e-mail provider, such as bounces and complaints.
         * Return true to switch it on; the IARF_EMAIL_PROVIDER_EVENTS_ENABLED constant, when defined, takes precedence.
         */
        return function_exists( 'apply_filters' )
            ? (bool) apply_filters( 'iarf_email_provider_events_enabled', false )
            : false;
    }

    /**
     * Apply a normalized event.  Return values contain no recipient, raw event
     * ID, provider response, or message content and can safely be replayed.
     */
    public function apply( array $event ) {
        if ( ! $this->enabled ) return $this->error( 'email_provider_events_disabled', 'Provider delivery events are disabled.', 503 );
        $normalized = $this->normalize( $event );
        if ( false === $normalized ) return $this->error( 'invalid_email_provider_event', 'The provider delivery event is invalid.', 400 );
        if ( ! $this->events || ! is_object( $this->events ) || ! method_exists( $this->events, 'claim' ) ) {
            return $this->error( 'email_provider_event_store_unavailable', 'The provider delivery event store is unavailable.', 503 );
        }

        $canonical = function_exists( 'wp_json_encode' )
            ? wp_json_encode( $normalized['canonical'] )
            : json_encode( $normalized['canonical'] );
        $body_hash = is_string( $canonical ) ? hash( 'sha256', $canonical ) : '';
        try {
            $claim = $this->events->claim(
                $normalized['provider'],
                $normalized['event_id'],
                $normalized['event_type'],
                $normalized['provider'],
                $body_hash
            );
        } catch ( Throwable $error ) {
            return $this->error( 'email_provider_event_store_unavailable', 'The provider delivery event store is unavailable.', 503 );
        }
        if ( $this->is_error( $claim ) ) return $claim;
        if ( ! is_object( $claim ) || ! method_exists( $claim, 'is_fresh' ) ) {
            return $this->error( 'email_provider_event_store_unavailable', 'The provider delivery event store is unavailable.', 503 );
        }
        if ( ! $claim->is_fresh() ) {
            $result = method_exists( $claim, 'result' ) ? $claim->result() : null;
            return is_array( $result ) ? $result : $this->error( 'email_provider_event_store_unavailable', 'The provider delivery event result is unavailable.', 503 );
        }

        try {
            $result = $this->apply_fresh( $normalized );
            if ( $this->is_error( $result ) ) {
                if ( method_exists( $this->events, 'release' ) ) $this->events->release( $claim );
                return $result;
            }
            if ( ! method_exists( $this->events, 'complete' ) || ! $this->events->complete( $claim, $result ) ) {
                if ( method_exists( $this->events, 'release' ) ) $this->events->release( $claim );
                return $this->error( 'email_provider_event_store_unavailable', 'The provider delivery event could not be recorded safely.', 503 );
            }
            return $result;
        } catch ( Throwable $error ) {
            if ( method_exists( $this->events, 'release' ) ) $this->events->release( $claim );
            return $this->error( 'email_provider_event_unavailable', 'The provider delivery event could not be processed safely.', 503 );
        }
    }

    private function apply_fresh( array $event ) {
        $result = [
            'status' => 'applied',
            'event_type' => $event['event_type'],
            'suppression_applied' => false,
        ];

        if ( in_array( $event['event_type'], [ 'hard_bounce', 'complaint' ], true ) ) {
            $scope = 'hard_bounce' === $event['event_type'] ? 'global_all' : 'global_optional';
            $provider_outcome = 'hard_bounce' === $event['event_type'] ? 'bounced' : 'complained';
            $provider_key = 'provider-event:' . hash( 'sha256', $event['provider'] . '|' . $event['event_id'] );
            $inserted = $this->suppressions->add_hash(
                $event['email_hash'],
                $scope,
                $event['event_type'],
                'provider',
                $provider_key,
                0
            );
            if ( false === $inserted ) return $this->error( 'email_provider_suppression_unavailable', 'The provider suppression could not be applied safely.', 503 );
            // Suppression is the authoritative side effect. Observability is
            // deliberately best-effort so an optional recorder cannot make a
            // successfully applied provider event retry forever.
            try {
                $this->recorder->record( [
                    'stream' => 'provider',
                    'identity_key' => 'provider',
                    'outcome' => $provider_outcome,
                    'failure_code' => 'provider_' . $event['event_type'],
                    'failure_category' => 'provider',
                    'retryable' => false,
                    'provider_message_id' => $event['provider_message_id'],
                    'source_identity' => 'provider:' . $event['provider'] . ':' . hash( 'sha256', $event['event_id'] ),
                    'transport_key' => $event['provider'],
                    'timestamp' => $event['occurred_at'],
                ] );
            } catch ( Throwable $error ) {
                // The suppression has already been applied safely.
            }
            $result['suppression_applied'] = true;
            $result['operational_outcome'] = $provider_outcome;
            return $result;
        }

        $outcome = $event['event_type'];
        $retryable = 'deferred' === $event['event_type'];
        $this->recorder->record( [
            'stream' => 'provider',
            'identity_key' => 'provider',
            'outcome' => $outcome,
            'failure_code' => 'delivered' === $outcome ? '' : 'provider_' . $event['event_type'],
            'failure_category' => 'delivered' === $outcome ? 'none' : 'provider',
            'retryable' => $retryable,
            'provider_message_id' => $event['provider_message_id'],
            'source_identity' => 'provider:' . $event['provider'] . ':' . hash( 'sha256', $event['event_id'] ),
            'transport_key' => $event['provider'],
            'timestamp' => $event['occurred_at'],
        ] );
        $result['operational_outcome'] = $outcome;
        return $result;
    }

    private function normalize( array $event ) {
        $allowed = [ 'provider', 'event_id', 'event_type', 'recipient_email', 'provider_message_id', 'occurred_at' ];
        foreach ( array_keys( $event ) as $key ) if ( ! in_array( (string) $key, $allowed, true ) ) return false;
        $provider = strtolower( (string) ( $event['provider'] ?? '' ) );
        $event_id = trim( (string) ( $event['event_id'] ?? '' ) );
        $event_type = (string) ( $event['event_type'] ?? '' );
        $recipient = (string) ( $event['recipient_email'] ?? '' );
        if (
            '' === $provider
            || ! preg_match( '/\A[a-z0-9][a-z0-9_-]{0,63}\z/i', $provider )
            || ! in_array( $provider, self::PROVIDERS, true )
            || '' === $event_id
            || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,190}\z/', $event_id )
            || $this->contains_email( $event_id )
            || ! in_array( $event_type, self::EVENT_TYPES, true )
        ) return false;
        $normalized_email = IARF_Email_Suppression_Repository::normalize_email( $recipient );
        if ( '' === $normalized_email ) return false;
        $message_id = trim( (string) ( $event['provider_message_id'] ?? '' ) );
        if ( '' !== $message_id && ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,190}\z/', $message_id ) ) return false;
        if ( '' !== $message_id && preg_match( '/\A[a-f0-9]{64}\z/', $message_id ) ) return false;
        $occurred_at = $this->timestamp( $event['occurred_at'] ?? $this->now() );
        if ( false === $occurred_at ) return false;
        $email_hash = IARF_Email_Suppression_Repository::hash_email( $normalized_email );
        $canonical = [
            'provider' => strtolower( $provider ),
            'event_id_hash' => hash( 'sha256', $event_id ),
            'event_type' => $event_type,
            'email_hash' => $email_hash,
            'provider_message_id' => $message_id,
            'occurred_at' => $occurred_at,
        ];
        return [
            'provider' => strtolower( $provider ),
            'event_id' => $event_id,
            'event_type' => $event_type,
            'email_hash' => $email_hash,
            'provider_message_id' => $message_id,
            'occurred_at' => $occurred_at,
            'canonical' => $canonical,
        ];
    }

    private function timestamp( $value ) {
        if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/\A[1-9][0-9]{0,10}\z/', $value ) ) ) {
            $value = (int) $value;
        } elseif ( is_string( $value ) && preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value ) ) {
            try {
                $value = ( new DateTimeImmutable( $value ) )->getTimestamp();
            } catch ( Throwable $error ) {
                return false;
            }
        } else {
            return false;
        }
        $future_tolerance = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        $timestamp = (int) $value;
        $now = $this->now();
        return $timestamp > 0
            && $timestamp >= $now - self::MAX_EVENT_AGE_SECONDS
            && $timestamp <= $now + $future_tolerance
                ? $timestamp
                : false;
    }

    private function contains_email( $value ) {
        return (bool) preg_match( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $value );
    }

    private function is_error( $value ) { return class_exists( 'WP_Error' ) && $value instanceof WP_Error; }

    private function error( $code, $message, $status ) {
        return new WP_Error( $code, $message, [ 'status' => (int) $status ] );
    }

    private function now() { return max( 1, (int) call_user_func( $this->clock ) ); }
}
