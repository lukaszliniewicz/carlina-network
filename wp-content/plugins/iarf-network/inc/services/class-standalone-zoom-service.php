<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Application boundary for administrator-only, standalone Zoom meetings.
 *
 * The provider transport and credentials remain owned by the LMS Zoom
 * service. Keeping this adapter separate makes the standalone REST contract
 * explicit without changing group/LMS publication behaviour.
 */
final class IARF_Standalone_Zoom_Service {
    private $zoom_service;

    public function __construct( $zoom_service = null ) {
        $this->zoom_service = $zoom_service instanceof IARF_LMS_Zoom_Service
            ? $zoom_service
            : new IARF_LMS_Zoom_Service();
    }

    /**
     * Create or reconcile one meeting for an already-claimed request.
     *
     * @param array  $params    Validated standalone meeting fields.
     * @param string $effect_key Stable, non-secret idempotency effect identity.
     * @return array|WP_Error Provider-shaped internal projection with no host
     *                        secret or raw provider response.
     */
    public function create( array $params, $effect_key ) {
        return $this->zoom_service->create_standalone_meeting( $params, (string) $effect_key );
    }
}
