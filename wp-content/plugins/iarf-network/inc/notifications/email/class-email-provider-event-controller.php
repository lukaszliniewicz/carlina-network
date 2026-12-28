<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Signed ingress for one already-normalized provider delivery event.
 *
 * This is deliberately provider-neutral. A future Google Workspace DSN
 * mailbox adapter (or another provider adapter) must authenticate to this
 * boundary and submit its normalized event; this controller does not fetch,
 * parse, or otherwise connect to any provider.
 */
final class IARF_Email_Provider_Event_Controller {
    const ROUTE = '/email/provider-events';
    const PURPOSE = 'email_provider_event_ingress';
    const SCOPE = 'email_provider_events';
    const MAXIMUM_BODY_BYTES = 8192;
    // A digest to every member comes back as a delivery report for each.
    const RATE_LIMIT = 1200;
    const RATE_WINDOW_SECONDS = 60;

    private static $instance;
    private $gateway;
    private $service;
    private $rate_limiter;

    public function __construct( $gateway = null, $service = null, $rate_limiter = null ) {
        $this->gateway = $gateway;
        $this->service = $service;
        $this->rate_limiter = is_callable( $rate_limiter )
            ? $rate_limiter
            : [ __CLASS__, 'rate_limit' ];
    }

    public static function instance() {
        if ( ! self::$instance instanceof self ) self::$instance = new self();
        return self::$instance;
    }

    public static function register_routes() {
        if ( ! function_exists( 'register_rest_route' ) ) return;
        $controller = self::instance();
        register_rest_route( 'iarf/v1', self::ROUTE, [
            'methods'             => 'POST',
            'callback'            => [ $controller, 'receive' ],
            'permission_callback' => [ $controller, 'verify_request' ],
        ] );
    }

    /**
     * Public, non-secret contract metadata for route inventory and adapters.
     */
    public static function route_metadata() {
        return [
            'route' => '/iarf/v1' . self::ROUTE,
            'method' => 'POST',
            'authentication' => [
                'mode' => 'signed_service_request_hmac_v1',
                'purpose' => self::PURPOSE,
                'scope' => self::SCOPE,
                'cookie_or_admin_authentication' => false,
            ],
            'request' => [
                'content_type' => 'application/json',
                'maximum_body_bytes' => self::MAXIMUM_BODY_BYTES,
                'single_event_only' => true,
                'strict_fields' => [
                    'provider', 'event_id', 'event_type', 'recipient_email',
                    'provider_message_id', 'occurred_at',
                ],
            ],
            'side_effects' => [
                'durable_provider_event_claim',
                'hard_bounce_global_suppression',
                'complaint_optional_stream_suppression',
            ],
            'idempotency' => [
                'request_nonce_replay_protected' => true,
                'provider_event_id_durable' => true,
            ],
            'configuration' => [
                'protected_secret_constants' => [
                    'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET',
                    'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET_NEXT',
                ],
                'processing_enabled_by_default' => false,
            ],
            'response' => [
                'contains_recipient' => false,
                'contains_event_id' => false,
                'contains_provider_message_id' => false,
                'contains_provider_content' => false,
            ],
        ];
    }

    /**
     * REST permission callback. Authenticate exact bytes before JSON parsing.
     */
    public function verify_request( $request ) {
        $gateway = $this->gateway();
        if ( ! $gateway instanceof IARF_Integration_Gateway ) {
            // Keep an unavailable gateway indistinguishable from an invalid
            // credential to unauthenticated callers.
            return $this->error( 'invalid_service_request', 401 );
        }

        return $gateway->verify_service_request(
            $request,
            self::PURPOSE,
            self::SCOPE,
            [
                'maximum_body_bytes' => self::MAXIMUM_BODY_BYTES,
                'clock_window'       => 300,
                'replay_ttl'         => 600,
                'content_types'      => [ 'application/json' ],
                'rate_limiter'       => $this->rate_limiter,
            ]
        );
    }

    /**
     * REST callback. The service authentication context is only set by the
     * signed verifier, and parsing starts only after that proof exists.
     */
    public function receive( $request ) {
        if (
            ! class_exists( 'IARF_Service_Authentication_Context' )
            || IARF_Service_Authentication_Context::scope( $request ) !== self::SCOPE
        ) {
            return $this->error( 'invalid_service_request', 401 );
        }

        $payload = $this->parse_payload( $request );
        if ( ! is_array( $payload ) ) return $this->error( 'invalid_email_provider_event', 400 );

        $service = $this->service();
        if ( ! $service instanceof IARF_Email_Provider_Event_Service ) {
            return $this->error( 'email_provider_events_unavailable', 503 );
        }

        $result = $service->apply( $payload );
        if ( $this->is_error( $result ) ) return $this->map_service_error( $result );
        if ( ! is_array( $result ) ) return $this->error( 'email_provider_events_unavailable', 503 );

        return $this->redact_result( $result );
    }

    public static function rate_limit( $scope, $key_id ) {
        if ( ! function_exists( 'iarf_rate_limit_identity' ) ) {
            return new WP_Error(
                'email_provider_events_unavailable',
                'Provider delivery events are unavailable.',
                [ 'status' => 503 ]
            );
        }
        return iarf_rate_limit_identity(
            'service_' . self::SCOPE,
            'authenticated-service:' . sanitize_key( (string) $scope ) . ':' . preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $key_id ),
            self::RATE_LIMIT,
            self::RATE_WINDOW_SECONDS
        );
    }

    private function gateway() {
        return $this->gateway ?: ( $GLOBALS['iarf_integration_gateway'] ?? null );
    }

    private function service() {
        return $this->service ?: new IARF_Email_Provider_Event_Service();
    }

    private function parse_payload( $request ) {
        if ( ! is_object( $request ) || ! method_exists( $request, 'get_body' ) ) return false;
        $body = (string) $request->get_body();
        if ( $body === '' || strlen( $body ) > self::MAXIMUM_BODY_BYTES ) return false;

        $payload = json_decode( $body, true, 8, JSON_BIGINT_AS_STRING );
        if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $payload ) || array_is_list( $payload ) ) {
            return false;
        }

        $fields = [
            'provider', 'event_id', 'event_type', 'recipient_email',
            'provider_message_id', 'occurred_at',
        ];
        $keys = array_keys( $payload );
        sort( $keys, SORT_STRING );
        $expected = $fields;
        sort( $expected, SORT_STRING );
        if ( $keys !== $expected ) return false;

        foreach ( [ 'provider', 'event_id', 'event_type', 'recipient_email', 'provider_message_id' ] as $field ) {
            if ( ! is_string( $payload[ $field ] ) ) return false;
        }
        if ( ! is_int( $payload['occurred_at'] ) && ! is_string( $payload['occurred_at'] ) ) return false;
        return $payload;
    }

    private function redact_result( array $result ) {
        $response = [
            'status' => ( $result['status'] ?? '' ) === 'applied' ? 'applied' : 'accepted',
        ];
        if ( isset( $result['event_type'] ) && in_array( $result['event_type'], IARF_Email_Provider_Event_Service::EVENT_TYPES, true ) ) {
            $response['event_type'] = $result['event_type'];
        }
        if ( array_key_exists( 'suppression_applied', $result ) ) {
            $response['suppression_applied'] = (bool) $result['suppression_applied'];
        }
        if ( isset( $result['operational_outcome'] ) && in_array( $result['operational_outcome'], [ 'delivered', 'deferred', 'failed', 'bounced', 'complained' ], true ) ) {
            $response['operational_outcome'] = $result['operational_outcome'];
        }
        return $response;
    }

    private function map_service_error( $error ) {
        $code = method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '';
        if ( $code === 'invalid_email_provider_event' ) return $this->error( 'invalid_email_provider_event', 400 );
        if ( $code === 'webhook_event_conflict' ) return $this->error( 'email_provider_event_conflict', 409 );
        return $this->error( 'email_provider_events_unavailable', 503 );
    }

    private function is_error( $value ) {
        return class_exists( 'WP_Error' ) && $value instanceof WP_Error;
    }

    private function error( $code, $status ) {
        $messages = [
            'invalid_service_request' => 'The service request could not be authenticated.',
            'invalid_email_provider_event' => 'The provider delivery event is invalid.',
            'email_provider_event_conflict' => 'The provider delivery event conflicts with a prior event.',
            'email_provider_events_unavailable' => 'Provider delivery events are unavailable.',
        ];
        return new WP_Error( $code, $messages[ $code ] ?? 'The request is unavailable.', [ 'status' => (int) $status ] );
    }
}
