<?php

if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Secret_Provider {
    public function get( $purpose, $slot = 'current' );
    public function metadata( $purpose );
}

/**
 * Secret material is deliberately not string-castable or serializable.
 */
final class IARF_Secret_Material {
    private $purpose;
    private $slot;
    private $key_id;
    private $material;

    public function __construct( $purpose, $slot, $key_id, $material ) {
        $this->purpose = sanitize_key( (string) $purpose );
        $this->slot = sanitize_key( (string) $slot );
        $this->key_id = (string) $key_id;
        $this->material = (string) $material;
    }

    public function purpose() { return $this->purpose; }
    public function slot() { return $this->slot; }
    public function key_id() { return $this->key_id; }

    /**
     * Server-only handoff to a cryptographic adapter.
     */
    public function reveal() { return $this->material; }

    public function __serialize() {
        throw new LogicException( 'Secret material cannot be serialized.' );
    }

    public function __toString() {
        throw new LogicException( 'Secret material cannot be stringified.' );
    }
}

/**
 * Purpose-scoped provider backed by protected host configuration.
 */
final class IARF_Host_Config_Secret_Provider implements IARF_Secret_Provider {
    private const PURPOSES = [
        'socket_jwt'           => 'IARF_SOCKET_JWT_SECRET',
        'socket_authorize'     => 'IARF_SOCKET_SERVICE_SECRET',
        'socket_event'         => 'IARF_SOCKET_EVENT_SECRET',
        'socket_redis_publish' => 'IARF_SOCKET_REDIS_PUBLISH_PASSWORD',
        'inbound_email_service'=> 'IARF_INBOUND_EMAIL_SERVICE_SECRET',
        // This credential authenticates a normalized event adapter. It is not
        // a Google, SMTP, or mailbox credential and must never be reused by a
        // provider-specific collector.
        'email_provider_event_ingress' => 'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET',
        'zoom_webhook'         => 'IARF_ZOOM_WEBHOOK_SECRET',
        'zoom_client'          => 'IARF_ZOOM_CLIENT_SECRET',
        // The Pandrator connection (TR-63a): a personal API token and the
        // Cloudflare Access service token in front of it. Host configuration
        // only; never options, logs or responses.
        'pandrator_token'      => 'IARF_PANDRATOR_TOKEN',
        'pandrator_access_client_id' => 'IARF_CLOUDFLARE_ACCESS_CLIENT_ID',
        'pandrator_access_client_secret' => 'IARF_CLOUDFLARE_ACCESS_CLIENT_SECRET',
        'document_sync'        => 'IARF_DOCS_SYNC_SERVICE_SECRET',
        'meeting_ics'          => 'IARF_MEETING_ICS_SECRET',
    ];

    private $minimum_bytes;

    public function __construct( $minimum_bytes = 32 ) {
        $this->minimum_bytes = max( 16, (int) $minimum_bytes );
    }

    public function get( $purpose, $slot = 'current' ) {
        $purpose = sanitize_key( (string) $purpose );
        $slot = sanitize_key( (string) $slot );
        if ( ! isset( self::PURPOSES[ $purpose ] ) || ! in_array( $slot, [ 'current', 'next' ], true ) ) {
            return $this->unavailable();
        }

        $base = self::PURPOSES[ $purpose ];
        $constant = $slot === 'next' ? $base . '_NEXT' : $base;
        if ( ! defined( $constant ) ) return $this->unavailable();
        $material = constant( $constant );
        if ( ! is_string( $material ) || strlen( $material ) < $this->minimum_bytes ) {
            return $this->unavailable();
        }

        $key_constant = $slot === 'next' ? $base . '_NEXT_KEY_ID' : $base . '_KEY_ID';
        $environment = function_exists( 'wp_get_environment_type' )
            ? sanitize_key( wp_get_environment_type() )
            : 'production';
        $key_id = defined( $key_constant ) && is_string( constant( $key_constant ) )
            ? constant( $key_constant )
            : $purpose . '-' . $environment . '-' . $slot;
        $key_id = (string) $key_id;
        if ( ! preg_match( '/^[a-zA-Z0-9_.:-]{1,128}$/', $key_id ) ) return $this->unavailable();

        return new IARF_Secret_Material( $purpose, $slot, $key_id, $material );
    }

    public function metadata( $purpose ) {
        $purpose = sanitize_key( (string) $purpose );
        $metadata = [
            'purpose' => $purpose,
            'environment' => function_exists( 'wp_get_environment_type' )
                ? sanitize_key( wp_get_environment_type() )
                : 'production',
        ];
        foreach ( [ 'current', 'next' ] as $slot ) {
            $material = $this->get( $purpose, $slot );
            $metadata[ $slot ] = [
                'configured' => $material instanceof IARF_Secret_Material,
                'key_id' => $material instanceof IARF_Secret_Material ? $material->key_id() : '',
            ];
        }
        return $metadata;
    }

    public static function purpose_for_constant( $constant_name ) {
        $constant_name = strtoupper( (string) $constant_name );
        foreach ( self::PURPOSES as $purpose => $constant ) {
            if ( $constant === $constant_name ) return $purpose;
        }
        return '';
    }

    private function unavailable() {
        return new WP_Error(
            'integration_not_configured',
            'This integration is not configured.',
            [ 'status' => 503 ]
        );
    }
}
