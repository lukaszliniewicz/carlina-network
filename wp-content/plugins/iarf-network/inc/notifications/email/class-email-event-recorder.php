<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Content-free outbound email observability boundary.
 *
 * This class is deliberately small.  It emits sanitized WordPress actions and
 * keeps a short aggregate in an option when WordPress is available; it never
 * receives an envelope recipient, subject, body, headers, or token.  Callers
 * should pass only stream/identity/result metadata.
 */
final class IARF_Email_Event_Recorder {
    const OPTION = 'iarf_email_delivery_metrics_v1';
    const RETENTION = 7 * DAY_IN_SECONDS;
    const BUCKET_SECONDS = HOUR_IN_SECONDS;
    const MAX_FAILURES = 12;
    const OUTCOMES = [ 'submitted', 'failed', 'suppressed', 'delivered', 'deferred', 'bounced', 'complained' ];
    const FAILURE_CATEGORIES = [ 'none', 'normalization', 'policy', 'suppression', 'transport', 'provider', 'configuration', 'unknown' ];

    private static $instance;
    private $clock;
    private $events;

    public function __construct( $clock = null, &$events = null ) {
        $this->clock = is_callable( $clock ) ? $clock : static function() { return time(); };
        if ( null === $events ) $events = [];
        $this->events =& $events;
    }

    public static function instance() {
        if ( ! self::$instance ) self::$instance = new self();
        return self::$instance;
    }

    public static function set_instance_for_tests( $instance ) { self::$instance = $instance; }
    public static function reset_for_tests() { self::$instance = null; }

    /** Record an attempt without accepting an address or message content. */
    public static function attempt_static( array $event ) {
        return self::instance()->attempt( $event );
    }

    /** Record a normalized terminal outcome. */
    public static function record_static( array $event ) {
        return self::instance()->record( $event );
    }

    public static function cleanup_static() {
        return self::instance()->cleanup();
    }

    public static function schedule_cleanup() {
        if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) return;
        $hook = 'iarf_email_observability_cleanup';
        if ( ! wp_next_scheduled( $hook ) ) wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', $hook );
    }

    public function attempt( array $event ) {
        $safe = $this->sanitize( $event, true );
        if ( false === $safe ) return false;
        $safe['kind'] = 'attempted';
        $this->events[] = $safe;
        $this->bound_events();
        $this->action( 'iarf_email_delivery_attempted', $safe );
        return $safe;
    }

    public function record( array $event ) {
        $safe = $this->sanitize( $event, false );
        if ( false === $safe ) return false;
        $this->events[] = $safe;
        $this->bound_events();
        try {
            $this->aggregate( $safe );
        } catch ( Throwable $error ) {
            // The in-request sanitized action remains useful even when an
            // optional aggregate option cannot be updated.
        }
        $this->action( 'iarf_email_delivery_recorded', $safe );
        $this->action( 'iarf_email_delivery_' . $safe['outcome'], $safe );
        return $safe;
    }

    /** Return only bounded, aggregated data for admin diagnostics. */
    public function snapshot( $window = null ) {
        $now = $this->now();
        $window = null === $window ? DAY_IN_SECONDS : max( HOUR_IN_SECONDS, min( self::RETENTION, (int) $window ) );
        $state = $this->load_state();
        $counts = [];
        $failures = [];
        foreach ( (array) ( $state['buckets'] ?? [] ) as $bucket ) {
            $at = (int) ( $bucket['at'] ?? 0 );
            if ( $at < $now - $window || $at > $now + HOUR_IN_SECONDS ) continue;
            foreach ( (array) ( $bucket['counts'] ?? [] ) as $stream => $outcomes ) {
                $stream = $this->stream_key( $stream );
                if ( false === $stream ) continue;
                foreach ( (array) $outcomes as $outcome => $count ) {
                    if ( ! in_array( $outcome, self::OUTCOMES, true ) ) continue;
                    if ( ! isset( $counts[ $stream ][ $outcome ] ) ) $counts[ $stream ][ $outcome ] = 0;
                    $counts[ $stream ][ $outcome ] += min( 1000000, max( 0, (int) $count ) );
                }
            }
            foreach ( (array) ( $bucket['failures'] ?? [] ) as $failure => $count ) {
                $failure = $this->failure_key( $failure );
                if ( false === $failure ) continue;
                $failures[ $failure ] = ( $failures[ $failure ] ?? 0 ) + min( 1000000, max( 0, (int) $count ) );
            }
        }
        arsort( $failures );
        return [
            'window_seconds' => $window,
            'generated_at' => $now,
            'counts' => $counts,
            'recent_failures' => array_slice( $failures, 0, self::MAX_FAILURES, true ),
        ];
    }

    public function events_for_tests() { return $this->events; }

    public function cleanup() {
        $state = $this->load_state();
        $cutoff = $this->now() - self::RETENTION;
        $buckets = [];
        foreach ( (array) ( $state['buckets'] ?? [] ) as $bucket ) {
            if ( (int) ( $bucket['at'] ?? 0 ) >= $cutoff ) $buckets[] = $bucket;
        }
        $state['buckets'] = array_slice( $buckets, -168 );
        $this->save_state( $state );
        return count( $buckets );
    }

    private function sanitize( array $event, $attempt ) {
        $allowed = [
            'stream', 'identity_key', 'outcome', 'failure_code', 'failure_category',
            'retryable', 'provider_message_id', 'source_identity', 'transport_key',
            'timestamp',
        ];
        foreach ( array_keys( $event ) as $key ) {
            if ( ! in_array( (string) $key, $allowed, true ) ) return false;
        }

        $stream = $this->stream_key( $event['stream'] ?? '' );
        $identity = $this->key( $event['identity_key'] ?? '', 64 );
        $transport = $this->key( $event['transport_key'] ?? '', 64 );
        $source = $this->source_identity( $event['source_identity'] ?? '' );
        if ( false === $stream || '' === $identity || false === $source ) return false;
        if ( '' !== $transport && false === $transport ) return false;

        $safe = [
            'stream' => $stream,
            'identity_key' => $identity,
            'transport_key' => '' === $transport ? 'unknown' : $transport,
            'source_identity' => '' === $source ? 'none' : $source,
            'timestamp' => $this->timestamp( $event['timestamp'] ?? $this->now() ),
        ];
        if ( false === $safe['timestamp'] ) return false;

        if ( $attempt ) return $safe;
        $outcome = sanitize_key( (string) ( $event['outcome'] ?? '' ) );
        if ( ! in_array( $outcome, self::OUTCOMES, true ) ) return false;
        $safe['outcome'] = $outcome;
        $safe['retryable'] = ! empty( $event['retryable'] );

        $failure_code = $this->key( $event['failure_code'] ?? '', 64 );
        $failure_category = $this->failure_key( $event['failure_category'] ?? '' );
        if ( false === $failure_code || false === $failure_category ) return false;
        if ( '' !== $failure_category && ! in_array( $failure_category, self::FAILURE_CATEGORIES, true ) ) return false;
        if ( 'failed' === $outcome && ( '' === $failure_code || '' === $failure_category ) ) return false;
        $safe['failure_code'] = $failure_code;
        $safe['failure_category'] = '' === $failure_category ? 'none' : $failure_category;

        $provider_id = $this->opaque_id( $event['provider_message_id'] ?? '' );
        if ( false === $provider_id ) return false;
        $safe['provider_message_id'] = $provider_id;
        return $safe;
    }

    private function stream_key( $stream ) {
        $stream = sanitize_key( (string) $stream );
        if ( '' === $stream ) return false;
        if ( in_array( $stream, [ 'provider', 'unknown' ], true ) ) return $stream;
        return class_exists( 'IARF_Email_Stream_Registry' ) && IARF_Email_Stream_Registry::has( $stream ) ? $stream : false;
    }

    private function failure_key( $value ) {
        $value = $this->key( $value, 64 );
        if ( false === $value ) return false;
        return $value;
    }

    private function key( $value, $max ) {
        $value = trim( (string) $value );
        if ( '' === $value ) return '';
        if ( $this->contains_sensitive( $value ) || $this->contains_token( $value ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) return false;
        $value = sanitize_key( $value );
        return '' !== $value && strlen( $value ) <= $max ? $value : false;
    }

    private function source_identity( $value ) {
        if ( '' === trim( (string) $value ) ) return '';
        if ( $this->contains_sensitive( $value ) || $this->contains_token( $value ) || preg_match( '/[\x00-\x1F\x7F]/', (string) $value ) ) return false;
        $value = trim( (string) $value );
        if ( strlen( $value ) > 128 ) return false;
        // Hash source labels as defense in depth.  This keeps future callers
        // from accidentally exposing a queue key or other source identifier.
        return 'h:' . hash( 'sha256', $value );
    }

    private function opaque_id( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value ) return '';
        if ( $this->contains_sensitive( $value ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) return false;
        // A raw token is indistinguishable from a provider ID at this layer;
        // reject the common 64-hex capability shape conservatively.
        if ( preg_match( '/\A[a-f0-9]{64}\z/', $value ) ) return false;
        return preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,190}\z/', $value ) ? $value : false;
    }

    private function contains_sensitive( $value ) {
        $value = (string) $value;
        return (bool) preg_match( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value );
    }

    private function contains_token( $value ) {
        return (bool) preg_match( '/\A[a-f0-9]{64}\z/', trim( (string) $value ) );
    }

    private function timestamp( $value ) {
        if ( is_numeric( $value ) ) {
            $value = (int) $value;
        } else {
            $value = strtotime( (string) $value . ' UTC' );
        }
        return $value > 0 && $value <= $this->now() + DAY_IN_SECONDS ? $value : false;
    }

    private function aggregate( array $event ) {
        $state = $this->load_state();
        $now = $this->now();
        $bucket_at = (int) floor( $now / self::BUCKET_SECONDS ) * self::BUCKET_SECONDS;
        $buckets = [];
        foreach ( (array) ( $state['buckets'] ?? [] ) as $bucket ) {
            if ( (int) ( $bucket['at'] ?? 0 ) >= $now - self::RETENTION ) $buckets[] = $bucket;
        }
        $index = null;
        foreach ( $buckets as $i => $bucket ) {
            if ( (int) ( $bucket['at'] ?? 0 ) === $bucket_at ) { $index = $i; break; }
        }
        if ( null === $index ) {
            $buckets[] = [ 'at' => $bucket_at, 'counts' => [], 'failures' => [] ];
            $index = count( $buckets ) - 1;
        }
        $bucket =& $buckets[ $index ];
        $stream = $event['stream'];
        $outcome = $event['outcome'];
        if ( ! isset( $bucket['counts'][ $stream ][ $outcome ] ) ) $bucket['counts'][ $stream ][ $outcome ] = 0;
        $bucket['counts'][ $stream ][ $outcome ] = min( 1000000, (int) $bucket['counts'][ $stream ][ $outcome ] + 1 );
        if ( 'failed' === $outcome ) {
            $failure = $event['failure_category'] . ':' . $event['failure_code'];
            $bucket['failures'][ $failure ] = min( 1000000, (int) ( $bucket['failures'][ $failure ] ?? 0 ) + 1 );
            arsort( $bucket['failures'] );
            $bucket['failures'] = array_slice( $bucket['failures'], 0, self::MAX_FAILURES, true );
        }
        unset( $bucket );
        usort( $buckets, static function( $a, $b ) { return (int) ( $a['at'] ?? 0 ) <=> (int) ( $b['at'] ?? 0 ); } );
        $state['buckets'] = array_slice( $buckets, -168 );
        $this->save_state( $state );
    }

    private function load_state() {
        if ( ! function_exists( 'get_option' ) ) return [ 'buckets' => [] ];
        $state = get_option( self::OPTION, [] );
        return is_array( $state ) && is_array( $state['buckets'] ?? null ) ? $state : [ 'buckets' => [] ];
    }

    private function save_state( array $state ) {
        if ( function_exists( 'update_option' ) ) update_option( self::OPTION, $state, false );
    }

    private function action( $hook, array $event ) {
        if ( function_exists( 'do_action' ) ) {
            try {
                do_action( $hook, $event );
            } catch ( Throwable $error ) {
                // Observability must never turn a submitted message into a
                // transport failure because an optional listener misbehaved.
            }
        }
    }

    private function bound_events() {
        if ( count( $this->events ) > 100 ) $this->events = array_slice( $this->events, -100 );
    }

    private function now() { return max( 1, (int) call_user_func( $this->clock ) ); }
}
