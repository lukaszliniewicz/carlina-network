<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Administrator-only REST boundary for one-off scheduled Zoom meetings. */
final class IARF_Admin_Zoom_Controller {
    private const OPERATION = 'POST:/iarf/v1/admin/zoom/meetings';
    private const MAX_TOPIC_LENGTH = 200;
    // Reserve 78 characters for the stable IARF-ADMIN marker and separator in
    // Zoom's 2000-character agenda field.
    private const MAX_AGENDA_LENGTH = 1922;
    private const MAX_DURATION = 1440;
    private $service;

    public function __construct( $service = null ) {
        $this->service = $service instanceof IARF_Standalone_Zoom_Service
            ? $service
            : new IARF_Standalone_Zoom_Service();
    }

    public function register_routes() {
        register_rest_route( 'iarf/v1', '/admin/zoom/meetings', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'create_meeting' ],
            'permission_callback' => [ $this, 'can_manage' ],
            'args'                => [
                'topic' => [
                    'type'        => 'string',
                    'required'    => true,
                    'minLength'   => 1,
                    'maxLength'   => self::MAX_TOPIC_LENGTH,
                    'description' => 'Meeting topic.',
                ],
                'start_at' => [
                    'type'        => 'string',
                    'required'    => true,
                    'format'      => 'date-time',
                    'description' => 'Future RFC3339 instant. The returned start_at is normalized to UTC.',
                ],
                'timezone' => [
                    'type'        => 'string',
                    'required'    => true,
                    'maxLength'   => 64,
                    'description' => 'IANA timezone used for the Zoom meeting display and provider request.',
                ],
                'duration_minutes' => [
                    'type'        => 'integer',
                    'required'    => true,
                    'minimum'     => 1,
                    'maximum'     => self::MAX_DURATION,
                    'description' => 'Meeting duration in minutes (1-1440).',
                ],
                'agenda' => [
                    'type'        => 'string',
                    'maxLength'   => self::MAX_AGENDA_LENGTH,
                    'description' => 'Optional human-readable agenda (up to 1922 characters). The remaining provider capacity is reserved for the reconciliation marker.',
                ],
                'idempotency_key' => [
                    'type'        => 'string',
                    'minLength'   => IARF_Request_Idempotency_Store::MIN_KEY_LENGTH,
                    'maxLength'   => IARF_Request_Idempotency_Store::MAX_KEY_LENGTH,
                    'pattern'     => IARF_Request_Idempotency_Store::KEY_PATTERN,
                    'description' => 'Required caller-stable retry key. May alternatively be sent as the Idempotency-Key header.',
                ],
            ],
            'iarf_mcp' => [
                'summary'          => 'Create one standalone scheduled Zoom meeting for the configured host. Administrator only.',
                'semantics'        => 'create',
                'side_effects'     => 'Creates exactly one scheduled meeting in the configured Zoom account. It does not create an LMS course, group meeting, poll, calendar event, or notification.',
                'targeting'        => 'Standalone Zoom meeting; administrator only. The host is deployment-configured and cannot be selected by the caller.',
                'idempotency'      => 'Required body.idempotency_key or Idempotency-Key header. Reuse the same key only with identical input; successful retries replay the bounded response. Ambiguous provider outcomes must be retried with that same key after reconciliation.',
                'time_contract'    => 'start_at must be a future RFC3339 instant and timezone must be an IANA identifier; response start_at is the same instant in UTC.',
                'strict_fields'    => 'Accepts only topic, start_at, timezone, duration_minutes, optional agenda, and the idempotency key. Host, password, start URL, and provider settings are not caller-controlled.',
                'response_contract' => 'Returns only id, join_url, start_at, timezone, duration_minutes, and status, plus replay flags on an idempotent retry. Never returns start_url, host key, passcode, access token, or raw provider data.',
            ],
        ] );
    }

    public function can_manage() {
        return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
    }

    public function create_meeting( $request ) {
        if ( ! $this->can_manage() ) {
            return self::error( 'rest_forbidden', 'Administrator access is required to create a standalone Zoom meeting.', 403 );
        }

        $payload = is_object( $request ) && method_exists( $request, 'get_json_params' )
            ? $request->get_json_params()
            : [];
        $payload = is_array( $payload ) ? $payload : [];
        $params = self::validate_payload( $payload );
        if ( is_wp_error( $params ) ) return $params;

        if ( ! class_exists( 'IARF_Request_Idempotency_Store' ) ) {
            return self::error( 'idempotency_unavailable', 'Standalone Zoom creation is temporarily unavailable.', 503 );
        }
        $key = IARF_Request_Idempotency_Store::key_from_request( $request, $payload );
        if ( is_wp_error( $key ) ) return $key;
        if ( '' === $key ) {
            return self::error( 'idempotency_required', 'Provide a stable idempotency_key or Idempotency-Key header for this creation request.', 400 );
        }

        $store = new IARF_Request_Idempotency_Store();
        $claim = $store->claim( get_current_user_id(), self::OPERATION, $key, $params );
        if ( is_wp_error( $claim ) && 'idempotency_recovery_required' === $claim->get_error_code() ) {
            $claim = $store->recover_ambiguous( get_current_user_id(), self::OPERATION, $key, $params );
        }
        if ( is_wp_error( $claim ) ) return $claim;
        if ( ! $claim->is_fresh() ) {
            return self::response( $store->replay( $claim ), $claim->status() );
        }

        $result = $this->service->create( $params, $claim->effect_key( 'zoom' ) );
        if ( is_wp_error( $result ) ) {
            $data = is_array( $result->get_error_data() ) ? $result->get_error_data() : [];
            // Keep a processing claim for transport/provider ambiguity. The
            // store will prevent a second provider effect until reconciliation
            // or explicit recovery is performed with the same key.
            if ( ( method_exists( $claim, 'is_recovery' ) && $claim->is_recovery() ) || ! empty( $data['ambiguous'] ) ) $store->mark_ambiguous( $claim );
            else $store->release( $claim );
            return self::sanitize_provider_error( $result );
        }

        $response = self::shape_response( $result, $params );
        if ( is_wp_error( $response ) ) {
            $response_data = is_array( $response->get_error_data() ) ? $response->get_error_data() : [];
            if ( ! empty( $response_data['ambiguous'] ) ) $store->mark_ambiguous( $claim );
            else $store->release( $claim );
            return $response;
        }
        if ( ! $store->complete( $claim, $response, 201 ) ) {
            // Provider state exists but the local replay checkpoint could not
            // be written. Keep the claim so an operator cannot accidentally
            // create another meeting with this key.
            $store->mark_ambiguous( $claim );
            return self::error( 'idempotency_completion_failed', 'The Zoom meeting was created but its replay record could not be saved. Retry with the same idempotency key after checking Zoom.', 503, [
                'retryable' => true,
                'ambiguous' => true,
            ] );
        }

        return self::response( $response, 201 );
    }

    private static function validate_payload( array $payload ) {
        $allowed = [ 'topic', 'start_at', 'timezone', 'duration_minutes', 'agenda', 'idempotency_key' ];
        $unknown = array_values( array_diff( array_keys( $payload ), $allowed ) );
        if ( $unknown ) {
            return self::error( 'invalid_zoom_request', 'The standalone Zoom request contains unsupported fields.', 400, [ 'fields' => $unknown ] );
        }

        $topic = $payload['topic'] ?? '';
        if ( ! is_string( $topic ) || '' === trim( $topic ) || mb_strlen( trim( $topic ) ) > self::MAX_TOPIC_LENGTH ) {
            return self::error( 'invalid_zoom_topic', 'topic must be a non-empty string of at most 200 characters.', 400 );
        }

        $timezone = $payload['timezone'] ?? '';
        if ( ! is_string( $timezone ) || ! in_array( $timezone, DateTimeZone::listIdentifiers(), true ) ) {
            return self::error( 'invalid_zoom_timezone', 'timezone must be a valid IANA timezone identifier.', 400 );
        }

        $start_at = $payload['start_at'] ?? '';
        if ( ! is_string( $start_at ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $start_at ) ) {
            return self::error( 'invalid_zoom_start_at', 'start_at must be an RFC3339 instant with an explicit offset.', 400 );
        }
        try {
            $instant = new DateTimeImmutable( $start_at );
        } catch ( Exception $exception ) {
            return self::error( 'invalid_zoom_start_at', 'start_at must be an RFC3339 instant with an explicit offset.', 400 );
        }
        $parse_errors = DateTimeImmutable::getLastErrors();
        if ( is_array( $parse_errors ) && ( (int) $parse_errors['warning_count'] > 0 || (int) $parse_errors['error_count'] > 0 ) ) {
            return self::error( 'invalid_zoom_start_at', 'start_at must be a real RFC3339 calendar date.', 400 );
        }
        if ( $instant->getTimestamp() <= time() ) {
            return self::error( 'invalid_zoom_start_at', 'start_at must be in the future.', 400 );
        }

        $duration_raw = $payload['duration_minutes'] ?? null;
        $duration = is_int( $duration_raw )
            ? $duration_raw
            : ( is_string( $duration_raw ) && preg_match( '/^\d+$/', $duration_raw ) ? (int) $duration_raw : 0 );
        if ( $duration < 1 || $duration > self::MAX_DURATION ) {
            return self::error( 'invalid_zoom_duration', 'duration_minutes must be an integer from 1 through 1440.', 400 );
        }

        $agenda = $payload['agenda'] ?? '';
        $agenda_length = is_string( $agenda ) && function_exists( 'mb_strlen' ) ? mb_strlen( $agenda ) : strlen( (string) $agenda );
        if ( ! is_string( $agenda ) || $agenda_length > self::MAX_AGENDA_LENGTH ) {
            return self::error( 'invalid_zoom_agenda', 'agenda must be a string of at most 1922 characters.', 400 );
        }

        return [
            'topic'            => trim( $topic ),
            'start_at'         => $instant->setTimezone( new DateTimeZone( 'UTC' ) )->format( DateTimeInterface::RFC3339 ),
            'timezone'         => $timezone,
            'duration_minutes' => $duration,
            'agenda'           => trim( $agenda ),
        ];
    }

    private static function shape_response( $result, array $params ) {
        if ( ! is_array( $result ) ) {
            return self::error( 'zoom_create_failed', 'Zoom returned an invalid meeting response.', 503, [ 'retryable' => true, 'ambiguous' => true ] );
        }
        $id = sanitize_text_field( (string) ( $result['id'] ?? '' ) );
        $join_url = (string) ( $result['join_url'] ?? '' );
        $parts = wp_parse_url( $join_url );
        $host = strtolower( (string) ( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ) );
        if ( '' === $id || ! preg_match( '#^https://[^\s]+$#i', $join_url ) || ( 'zoom.us' !== $host && ! str_ends_with( $host, '.zoom.us' ) ) ) {
            return self::error( 'zoom_create_failed', 'Zoom returned an invalid meeting response.', 503, [ 'retryable' => true, 'ambiguous' => true ] );
        }

        return [
            'id'               => $id,
            'join_url'         => $join_url,
            'start_at'         => $params['start_at'],
            'timezone'         => $params['timezone'],
            'duration_minutes' => (int) $params['duration_minutes'],
            'status'           => sanitize_text_field( (string) ( $result['status'] ?? 'waiting' ) ) ?: 'waiting',
        ];
    }

    private static function sanitize_provider_error( $error ) {
        $code = (string) $error->get_error_code();
        $messages = [
            'zoom_auth_required'              => 'Zoom authentication is missing or invalid.',
            'zoom_host_missing'               => 'A configured Zoom meeting host is unavailable.',
            'zoom_create_ambiguous'           => 'Zoom did not confirm whether the meeting was created. Retry with the same idempotency key after checking Zoom.',
            'zoom_create_failed'              => 'The Zoom meeting could not be created.',
            'zoom_idempotency_lookup_failed'  => 'The previous Zoom meeting could not be verified safely. Retry with the same idempotency key.',
            'zoom_idempotency_lookup_incomplete' => 'The previous Zoom meeting could not be verified safely. Retry with the same idempotency key.',
            'zoom_idempotency_lookup_invalid_response' => 'The previous Zoom meeting could not be verified safely. Retry with the same idempotency key.',
            'zoom_idempotency_lookup_ambiguous' => 'More than one matching Zoom meeting was found. Do not retry with a new key until the duplicates are reviewed.',
            'zoom_idempotency_verify_failed'  => 'The previous Zoom meeting could not be verified safely. Retry with the same idempotency key.',
            'zoom_idempotency_verify_invalid_response' => 'The previous Zoom meeting could not be verified safely. Retry with the same idempotency key.',
        ];
        $safe_code = isset( $messages[ $code ] ) ? $code : 'zoom_create_failed';
        $source_data = is_array( $error->get_error_data() ) ? $error->get_error_data() : [];
        $status = (int) ( $source_data['status'] ?? ( in_array( $safe_code, [ 'zoom_idempotency_lookup_ambiguous' ], true ) ? 409 : 503 ) );
        $safe_data = [
            'status'    => $status > 0 ? $status : 503,
            'retryable' => ! empty( $source_data['retryable'] ),
        ];
        if ( ! empty( $source_data['ambiguous'] ) ) $safe_data['ambiguous'] = true;
        return self::error( $safe_code, $messages[ $safe_code ], $safe_data['status'], $safe_data );
    }

    private static function response( array $data, $status = 200 ) {
        if ( ! class_exists( 'WP_REST_Response' ) ) return $data;
        $response = new WP_REST_Response( $data, (int) $status );
        if ( method_exists( $response, 'header' ) ) {
            $response->header( 'Cache-Control', 'no-store, private' );
            $response->header( 'X-Robots-Tag', 'noindex, nofollow' );
        }
        return $response;
    }

    private static function error( $code, $message, $status, array $data = [] ) {
        return new WP_Error( (string) $code, (string) $message, array_merge( [ 'status' => (int) $status ], $data ) );
    }
}
