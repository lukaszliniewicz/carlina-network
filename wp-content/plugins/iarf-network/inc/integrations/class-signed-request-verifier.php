<?php

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Authenticated_Service_Request {
    private $scope;
    private $key_id;
    private $correlation_id;
    private $body_sha256;
    private $timestamp;
    private $nonce;

    public function __construct( $scope, $key_id, $correlation_id, $body_sha256, $timestamp, $nonce ) {
        $this->scope = sanitize_key( (string) $scope );
        $this->key_id = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $key_id );
        $this->correlation_id = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $correlation_id );
        $this->body_sha256 = (string) $body_sha256;
        $this->timestamp = (int) $timestamp;
        $this->nonce = (string) $nonce;
    }

    public function scope() { return $this->scope; }
    public function key_id() { return $this->key_id; }
    public function correlation_id() { return $this->correlation_id; }
    public function body_sha256() { return $this->body_sha256; }
    public function timestamp() { return $this->timestamp; }
    public function nonce() { return $this->nonce; }
}

/**
 * Common exact-body HMAC, clock, replay, size and content-type boundary.
 */
final class IARF_Signed_Request_Verifier {
    private $provider;
    private $replay_store;
    private $clock;

    public function __construct(
        IARF_Secret_Provider $provider,
        IARF_Replay_Store $replay_store,
        $clock = null
    ) {
        $this->provider = $provider;
        $this->replay_store = $replay_store;
        $this->clock = is_callable( $clock ) ? $clock : static fn() => time();
    }

    public static function canonical_payload( $scope, $method, $path, $timestamp, $nonce, $body ) {
        return implode( "\n", [
            'IARF-HMAC-V1',
            sanitize_key( (string) $scope ),
            strtoupper( (string) $method ),
            (string) $path,
            (string) (int) $timestamp,
            (string) $nonce,
            hash( 'sha256', (string) $body ),
        ] );
    }

    public static function signature( $secret, $scope, $method, $path, $timestamp, $nonce, $body ) {
        return 'v1=' . hash_hmac(
            'sha256',
            self::canonical_payload( $scope, $method, $path, $timestamp, $nonce, $body ),
            (string) $secret
        );
    }

    public function verify( $request, $purpose, $scope, array $options = [] ) {
        if (
            ! is_object( $request )
            || ! method_exists( $request, 'get_body' )
            || ! method_exists( $request, 'get_header' )
            || ! method_exists( $request, 'get_method' )
            || ! method_exists( $request, 'get_route' )
        ) {
            return $this->error( 'invalid_service_request', 401 );
        }

        $maximum_body_bytes = max( 1, (int) ( $options['maximum_body_bytes'] ?? 65536 ) );
        $clock_window = max( 30, min( 900, (int) ( $options['clock_window'] ?? 300 ) ) );
        $replay_ttl = max( $clock_window * 2, (int) ( $options['replay_ttl'] ?? 600 ) );
        $allowed_types = (array) ( $options['content_types'] ?? [ 'application/json' ] );

        $body = (string) $request->get_body();
        if ( strlen( $body ) > $maximum_body_bytes ) {
            return $this->error( 'service_request_too_large', 413 );
        }
        $content_type = strtolower( trim( explode( ';', (string) $request->get_header( 'content-type' ), 2 )[0] ) );
        if ( ! in_array( $content_type, $allowed_types, true ) ) {
            return $this->error( 'invalid_service_content_type', 415 );
        }

        $timestamp = (string) $request->get_header( 'x-iarf-timestamp' );
        $nonce = (string) $request->get_header( 'x-iarf-nonce' );
        $signature = strtolower( (string) $request->get_header( 'x-iarf-signature' ) );
        $key_id = (string) $request->get_header( 'x-iarf-key-id' );
        $now = (int) call_user_func( $this->clock );
        if (
            ! preg_match( '/^\d{10}$/', $timestamp )
            || abs( $now - (int) $timestamp ) > $clock_window
            || ! preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $nonce )
            || ! preg_match( '/^v1=[a-f0-9]{64}$/', $signature )
            || ( $key_id !== '' && ! preg_match( '/^[A-Za-z0-9_.:-]{1,128}$/', $key_id ) )
        ) {
            return $this->error( 'invalid_service_request', 401 );
        }

        $materials = [];
        foreach ( [ 'current', 'next' ] as $slot ) {
            $material = $this->provider->get( $purpose, $slot );
            if ( $material instanceof IARF_Secret_Material ) $materials[] = $material;
        }
        if ( $key_id !== '' ) {
            $materials = array_values( array_filter(
                $materials,
                static fn( IARF_Secret_Material $material ) => hash_equals( $material->key_id(), $key_id )
            ) );
        } else {
            $materials = array_values( array_filter(
                $materials,
                static fn( IARF_Secret_Material $material ) => $material->slot() === 'current'
            ) );
        }
        if ( $materials === [] ) return $this->error( 'invalid_service_request', 401 );

        $method = strtoupper( (string) $request->get_method() );
        $path = (string) $request->get_route();
        $matched = null;
        foreach ( $materials as $material ) {
            $expected = self::signature(
                $material->reveal(),
                $scope,
                $method,
                $path,
                (int) $timestamp,
                $nonce,
                $body
            );
            if ( hash_equals( $expected, $signature ) ) {
                $matched = $material;
                break;
            }
        }
        if ( ! $matched ) return $this->error( 'invalid_service_request', 401 );

        if ( isset( $options['rate_limiter'] ) && is_callable( $options['rate_limiter'] ) ) {
            $limited = call_user_func( $options['rate_limiter'], $scope, $matched->key_id() );
            if ( is_wp_error( $limited ) ) return $limited;
        }

        $replay_key = (int) $timestamp . '|' . $nonce;
        if ( ! $this->replay_store->claim( $scope, $replay_key, $replay_ttl, $now ) ) {
            return $this->error( 'service_request_replayed', 409 );
        }

        $correlation_id = (string) $request->get_header( 'x-iarf-correlation-id' );
        if ( ! preg_match( '/^[A-Za-z0-9_.:-]{1,128}$/', $correlation_id ) ) {
            $correlation_id = 'req-' . substr( hash( 'sha256', $scope . '|' . $timestamp . '|' . $nonce ), 0, 24 );
        }
        IARF_Service_Authentication_Context::mark( $request, $scope, $matched->key_id() );

        return new IARF_Authenticated_Service_Request(
            $scope,
            $matched->key_id(),
            $correlation_id,
            hash( 'sha256', $body ),
            (int) $timestamp,
            $nonce
        );
    }

    private function error( $code, $status ) {
        $messages = [
            'service_request_too_large'    => 'The service request is too large.',
            'invalid_service_content_type' => 'The service request content type is not supported.',
            'service_request_replayed'     => 'The service request has already been processed.',
        ];
        return new WP_Error(
            $code,
            $messages[ $code ] ?? 'The service request could not be authenticated.',
            [ 'status' => (int) $status ]
        );
    }
}
