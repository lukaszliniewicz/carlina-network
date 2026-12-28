<?php

if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Webhook_Adapter {
    public function authenticate( $request );
}

final class IARF_Verified_Webhook {
    private $provider;
    private $event_id;
    private $event_type;
    private $account_id;
    private $body_hash;
    private $key_id;
    private $payload;

    public function __construct(
        $provider,
        $event_id,
        $event_type,
        $account_id,
        $body_hash,
        $key_id,
        array $payload
    ) {
        $this->provider = sanitize_key( (string) $provider );
        $this->event_id = (string) $event_id;
        $this->event_type = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $event_type );
        $this->account_id = (string) $account_id;
        $this->body_hash = strtolower( (string) $body_hash );
        $this->key_id = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $key_id );
        $this->payload = $payload;
    }

    public function provider() { return $this->provider; }
    public function event_id() { return $this->event_id; }
    public function event_type() { return $this->event_type; }
    public function account_id() { return $this->account_id; }
    public function body_hash() { return $this->body_hash; }
    public function key_id() { return $this->key_id; }
    public function payload() { return $this->payload; }
}

final class IARF_Webhook_Dispatch_Result {
    private $response;
    private $after_commit;

    public function __construct( array $response, $after_commit = null ) {
        $this->response = $response;
        $this->after_commit = is_callable( $after_commit ) ? $after_commit : null;
    }

    public function response() { return $this->response; }
    public function after_commit() { return $this->after_commit; }
}

interface IARF_Webhook_Transaction_Boundary {
    public function begin();
    public function commit();
    public function rollback();
}

final class IARF_Null_Webhook_Transaction_Boundary implements IARF_Webhook_Transaction_Boundary {
    public function begin() { return true; }
    public function commit() { return true; }
    public function rollback() { return true; }
}

final class IARF_WordPress_Webhook_Transaction_Boundary implements IARF_Webhook_Transaction_Boundary {
    public function begin() {
        global $wpdb;
        return is_object( $wpdb ) && false !== $wpdb->query( 'START TRANSACTION' );
    }
    public function commit() {
        global $wpdb;
        return is_object( $wpdb ) && false !== $wpdb->query( 'COMMIT' );
    }
    public function rollback() {
        global $wpdb;
        return is_object( $wpdb ) && false !== $wpdb->query( 'ROLLBACK' );
    }
}

/**
 * Zoom-specific exact-byte verification and schema normalization.
 */
final class IARF_Zoom_Webhook_Adapter implements IARF_Webhook_Adapter {
    private $secrets;
    private $expected_account;
    private $clock;

    public function __construct(
        IARF_Secret_Provider $secrets,
        $expected_account,
        $clock = null
    ) {
        $this->secrets = $secrets;
        $this->expected_account = is_callable( $expected_account )
            ? $expected_account
            : static fn() => (string) $expected_account;
        $this->clock = is_callable( $clock ) ? $clock : static fn() => time();
    }

    public function authenticate( $request ) {
        if (
            ! is_object( $request )
            || ! method_exists( $request, 'get_body' )
            || ! method_exists( $request, 'get_header' )
        ) {
            return $this->error( 'invalid_zoom_webhook', 400 );
        }
        $content_type = strtolower( trim( explode(
            ';',
            (string) $request->get_header( 'content-type' ),
            2
        )[0] ) );
        $raw_body = (string) $request->get_body();
        if ( $content_type !== 'application/json' ) return $this->error( 'invalid_zoom_content_type', 415 );
        if ( $raw_body === '' || strlen( $raw_body ) > 256 * 1024 ) {
            return $this->error( 'invalid_zoom_webhook', $raw_body === '' ? 400 : 413 );
        }

        $timestamp = (string) $request->get_header( 'x-zm-request-timestamp' );
        $signature = strtolower( (string) $request->get_header( 'x-zm-signature' ) );
        $now = (int) call_user_func( $this->clock );
        if (
            ! preg_match( '/^\d{10}$/', $timestamp )
            || abs( $now - (int) $timestamp ) > 300
            || ! preg_match( '/^v0=[a-f0-9]{64}$/', $signature )
        ) {
            return $this->error( 'invalid_zoom_signature', 401 );
        }

        $matched = null;
        foreach ( [ 'current', 'next' ] as $slot ) {
            $material = $this->secrets->get( 'zoom_webhook', $slot );
            if ( ! $material instanceof IARF_Secret_Material ) continue;
            $expected = 'v0=' . hash_hmac(
                'sha256',
                'v0:' . $timestamp . ':' . $raw_body,
                $material->reveal()
            );
            if ( hash_equals( $expected, $signature ) ) {
                $matched = $material;
                break;
            }
        }
        if ( ! $matched ) return $this->error( 'invalid_zoom_signature', 401 );

        $document = json_decode( $raw_body, true, 16, JSON_BIGINT_AS_STRING );
        if (
            ! is_array( $document )
            || json_last_error() !== JSON_ERROR_NONE
            || ! is_string( $document['event'] ?? null )
            || ! is_array( $document['payload'] ?? null )
        ) {
            return $this->error( 'invalid_zoom_webhook', 400 );
        }

        $event_type = (string) $document['event'];
        $tracking_id = trim( (string) $request->get_header( 'x-zm-trackingid' ) );
        if (
            $tracking_id !== ''
            && ! preg_match( '/^[A-Za-z0-9_.:-]{1,256}$/', $tracking_id )
        ) {
            return $this->error( 'invalid_zoom_webhook', 400 );
        }
        $body_hash = hash( 'sha256', $raw_body );

        if ( $event_type === 'endpoint.url_validation' ) {
            $plain_token = $document['payload']['plainToken'] ?? null;
            if (
                ! is_string( $plain_token )
                || $plain_token === ''
                || strlen( $plain_token ) > 512
                || preg_match( '/[\x00-\x1f\x7f]/', $plain_token )
            ) {
                return $this->error( 'invalid_zoom_webhook', 400 );
            }
            // The tracking header is not signed, so the event id is derived from the signed token alone.
            $event_id = 'url-validation:' . hash( 'sha256', $plain_token );
            return new IARF_Verified_Webhook(
                'zoom',
                $event_id,
                $event_type,
                '',
                $body_hash,
                $matched->key_id(),
                [
                    'response' => [
                        'plainToken'     => $plain_token,
                        'encryptedToken' => hash_hmac(
                            'sha256',
                            $plain_token,
                            $matched->reveal()
                        ),
                    ],
                ]
            );
        }

        if ( $event_type !== 'recording.completed' ) {
            return $this->error( 'unsupported_zoom_event', 422 );
        }

        $account_id = $document['payload']['account_id'] ?? null;
        $expected_account = trim( (string) call_user_func( $this->expected_account ) );
        if ( $expected_account === '' ) return $this->error( 'zoom_integration_not_configured', 503 );
        if ( ! is_string( $account_id ) || ! hash_equals( $expected_account, $account_id ) ) {
            return $this->error( 'zoom_account_mismatch', 403 );
        }

        $event_timestamp = $document['event_ts'] ?? null;
        $object = $document['payload']['object'] ?? null;
        $meeting_id = is_array( $object ) ? (string) ( $object['id'] ?? '' ) : '';
        $meeting_uuid = is_array( $object ) ? (string) ( $object['uuid'] ?? '' ) : '';
        $recording_url = is_array( $object ) ? trim( (string) ( $object['share_url'] ?? '' ) ) : '';
        if (
            ! preg_match( '/^\d{10,16}$/', (string) $event_timestamp )
            || ! preg_match( '/^\d{1,32}$/', $meeting_id )
            || strlen( $meeting_uuid ) > 256
            || ! $this->valid_recording_url( $recording_url )
        ) {
            return $this->error( 'invalid_zoom_webhook', 400 );
        }
        // The tracking header is not signed: a retry with another one is the same signed event.
        $event_id = implode( ':', [
            'recording.completed',
            (string) $event_timestamp,
            $meeting_uuid !== '' ? $meeting_uuid : $meeting_id,
        ] );

        return new IARF_Verified_Webhook(
            'zoom',
            $event_id,
            $event_type,
            $account_id,
            $body_hash,
            $matched->key_id(),
            [
                'meeting_id'    => $meeting_id,
                'meeting_uuid'  => $meeting_uuid,
                'recording_url' => $recording_url,
                'event_ts'      => (string) $event_timestamp,
            ]
        );
    }

    private function valid_recording_url( $url ) {
        if (
            ! is_string( $url )
            || $url === ''
            || strlen( $url ) > 2048
            || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
        ) return false;
        $parts = parse_url( $url );
        if (
            ! is_array( $parts )
            || strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== 'https'
            || empty( $parts['host'] )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
            || ( isset( $parts['port'] ) && (int) $parts['port'] !== 443 )
        ) return false;
        $host = strtolower( rtrim( (string) $parts['host'], '.' ) );
        foreach ( [ 'zoom.us', 'zoom.com', 'zoomgov.com' ] as $base ) {
            if ( $host === $base || str_ends_with( $host, '.' . $base ) ) return true;
        }
        return false;
    }

    private function error( $code, $status ) {
        $messages = [
            'invalid_zoom_content_type'      => 'The Zoom webhook content type is invalid.',
            'invalid_zoom_signature'         => 'Zoom webhook authentication failed.',
            'unsupported_zoom_event'         => 'The Zoom webhook event type is not supported.',
            'zoom_account_mismatch'           => 'The Zoom webhook belongs to another account.',
            'zoom_integration_not_configured' => 'The Zoom integration is not configured.',
        ];
        return new WP_Error(
            $code,
            $messages[ $code ] ?? 'The Zoom webhook request is invalid.',
            [ 'status' => (int) $status ]
        );
    }
}

/**
 * Common provider ingress boundary: authenticate, normalize, rate, claim,
 * dispatch transactionally, and persist a replay-safe result.
 */
final class IARF_Signed_Webhook_Framework {
    private $adapters;
    private $events;
    private $rate_limiter;
    private $transactions;
    private $verified = [];

    public function __construct(
        array $adapters,
        IARF_Webhook_Event_Store $events,
        $rate_limiter = null,
        ?IARF_Webhook_Transaction_Boundary $transactions = null
    ) {
        $this->adapters = $adapters;
        $this->events = $events;
        $this->rate_limiter = is_callable( $rate_limiter )
            ? $rate_limiter
            : static fn() => false;
        $this->transactions = $transactions ?: new IARF_Null_Webhook_Transaction_Boundary();
    }

    public static function default_framework(
        IARF_Secret_Provider $secrets,
        IARF_Webhook_Event_Store $events
    ) {
        return new self(
            [
                'zoom' => new IARF_Zoom_Webhook_Adapter(
                    $secrets,
                    static fn() => (string) get_option( 'iarf_zoom_account_id', '' )
                ),
            ],
            $events,
            static function( $provider, $key_id ) {
                return function_exists( 'iarf_rate_limit_identity' )
                    ? iarf_rate_limit_identity(
                        'webhook_' . sanitize_key( (string) $provider ),
                        'verified-key:' . (string) $key_id,
                        600, // A meeting that fills up sends one message for each person who joins.
                        defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60
                    )
                    : false;
            },
            new IARF_WordPress_Webhook_Transaction_Boundary()
        );
    }

    public function authenticate( $request, $provider ) {
        $provider = sanitize_key( (string) $provider );
        $adapter = $this->adapters[ $provider ] ?? null;
        if ( ! $adapter instanceof IARF_Webhook_Adapter ) {
            return new WP_Error( 'unsupported_webhook_provider', 'The webhook provider is not supported.', [ 'status' => 404 ] );
        }
        $verified = $adapter->authenticate( $request );
        if ( is_wp_error( $verified ) ) return $verified;
        if ( ! $verified instanceof IARF_Verified_Webhook ) {
            return new WP_Error( 'invalid_webhook_event', 'The webhook event is invalid.', [ 'status' => 400 ] );
        }

        $limited = call_user_func( $this->rate_limiter, $provider, $verified->key_id() );
        if ( is_wp_error( $limited ) ) return $limited;

        $this->verified[ $this->request_id( $request ) ] = $verified;
        if ( class_exists( 'IARF_Service_Authentication_Context' ) ) {
            IARF_Service_Authentication_Context::mark(
                $request,
                $provider . '_webhook',
                $verified->key_id()
            );
        }
        return true;
    }

    public function dispatch( $request, $provider, $handler ) {
        $request_id = $this->request_id( $request );
        $verified = $this->verified[ $request_id ] ?? null;
        unset( $this->verified[ $request_id ] );
        if (
            ! $verified instanceof IARF_Verified_Webhook
            || ! hash_equals( $verified->provider(), sanitize_key( (string) $provider ) )
            || ! is_callable( $handler )
        ) {
            return new WP_Error( 'webhook_not_authenticated', 'The webhook request is not authenticated.', [ 'status' => 401 ] );
        }

        $claim = $this->events->claim(
            $verified->provider(),
            $verified->event_id(),
            $verified->event_type(),
            $verified->account_id(),
            $verified->body_hash()
        );
        if ( is_wp_error( $claim ) ) return $claim;
        if ( $claim->is_idempotent() ) return $claim->result();

        if ( ! $this->transactions->begin() ) {
            $this->events->release( $claim );
            return new WP_Error( 'webhook_event_unavailable', 'The webhook event could not be processed.', [ 'status' => 503 ] );
        }

        $after_commit = null;
        try {
            $result = call_user_func( $handler, $verified );
            if ( is_wp_error( $result ) ) {
                $this->transactions->rollback();
                $data = method_exists( $result, 'get_error_data' ) ? $result->get_error_data() : [];
                $status = is_array( $data ) ? (int) ( $data['status'] ?? 500 ) : 500;
                if ( $status >= 400 && $status < 500 ) {
                    if ( ! $this->events->reject( $claim, $result ) ) {
                        $this->events->release( $claim );
                        return new WP_Error( 'webhook_event_unavailable', 'The webhook event could not be processed.', [ 'status' => 503 ] );
                    }
                } else {
                    $this->events->release( $claim );
                }
                return $result;
            }
            if ( $result instanceof IARF_Webhook_Dispatch_Result ) {
                $after_commit = $result->after_commit();
                $result = $result->response();
            }
            if ( ! is_array( $result ) ) {
                throw new RuntimeException( 'Webhook handlers must return an array or WP_Error.' );
            }
            if ( ! $this->events->complete( $claim, $result ) ) {
                throw new RuntimeException( 'Webhook event completion failed.' );
            }
            if ( ! $this->transactions->commit() ) {
                throw new RuntimeException( 'Webhook transaction commit failed.' );
            }
        } catch ( Throwable $error ) {
            $this->transactions->rollback();
            $this->events->release( $claim );
            return new WP_Error( 'webhook_event_failed', 'The webhook event could not be processed.', [ 'status' => 500 ] );
        }

        if ( is_callable( $after_commit ) ) {
            try {
                call_user_func( $after_commit );
            } catch ( Throwable $error ) {
                if ( function_exists( 'iarf_security_audit_event' ) ) {
                    iarf_security_audit_event( 'webhook_after_commit_failed', [
                        'source'   => $verified->provider(),
                        'event_id' => substr( hash( 'sha256', $verified->event_id() ), 0, 24 ),
                        'result'   => 'failed',
                    ] );
                }
            }
        }
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'webhook_processed', [
                'source'   => $verified->provider(),
                'event_id' => substr( hash( 'sha256', $verified->event_id() ), 0, 24 ),
                'result'   => 'success',
                'key_id'   => $verified->key_id(),
            ] );
        }
        return $result;
    }

    private function request_id( $request ) {
        return is_object( $request ) ? spl_object_id( $request ) : 0;
    }
}
