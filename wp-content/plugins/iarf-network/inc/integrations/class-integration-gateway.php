<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Narrow integration boundary; domain behavior remains in domain services.
 */
final class IARF_Integration_Gateway {
    private $provider;
    private $signed_requests;

    public function __construct(
        IARF_Secret_Provider $provider,
        IARF_Signed_Request_Verifier $signed_requests
    ) {
        $this->provider = $provider;
        $this->signed_requests = $signed_requests;
    }

    public static function default_gateway() {
        $provider = new IARF_Host_Config_Secret_Provider();
        return new self(
            $provider,
            new IARF_Signed_Request_Verifier( $provider, new IARF_WordPress_Replay_Store() )
        );
    }

    public function secrets() { return $this->provider; }

    public function verify_service_request( $request, $purpose, $scope, array $options = [] ) {
        return $this->signed_requests->verify( $request, $purpose, $scope, $options );
    }

    public function secret_for_constant( $constant_name, $slot = 'current' ) {
        $purpose = IARF_Host_Config_Secret_Provider::purpose_for_constant( $constant_name );
        return $purpose !== '' ? $this->provider->get( $purpose, $slot ) : new WP_Error(
            'integration_not_configured',
            'This integration is not configured.',
            [ 'status' => 503 ]
        );
    }
}
