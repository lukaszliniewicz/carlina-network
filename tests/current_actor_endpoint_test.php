<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['current_actor_user'] = null;
$GLOBALS['current_actor_caps'] = [];
$GLOBALS['current_actor_super_admin'] = false;
$GLOBALS['current_actor_projection'] = [];

class WP_Error {
    public function __construct(
        private string $code,
        private string $message,
        private array $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

class IARF_Frontend_Capability_Projection {
    public static function for_current_user(): array {
        return $GLOBALS['current_actor_projection'];
    }
}

function wp_get_current_user() {
    return $GLOBALS['current_actor_user'];
}

function current_user_can( $capability ): bool {
    return ! empty( $GLOBALS['current_actor_caps'][ (string) $capability ] );
}

function is_super_admin( $user_id = 0 ): bool {
    unset( $user_id );
    return (bool) $GLOBALS['current_actor_super_admin'];
}

function current_actor_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Current actor endpoint test failed: {$message}\n" );
        exit( 1 );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-profile-completion-gate.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-system-service.php';

$service = new IARF_System_Service();

$GLOBALS['current_actor_user'] = (object) [
    'ID'            => 7,
    'user_login'    => 'luke',
    'user_nicename' => 'example-person',
    'display_name'  => 'Example Person',
    'roles'         => [ 'administrator', 'iarf_member' ],
];
$GLOBALS['current_actor_caps'] = [
    'manage_options' => true,
    'bp_moderate'    => true,
];
$GLOBALS['current_actor_projection'] = [
    'account_state' => 'approved',
    'policy_version' => '2026-08-19.1',
    'actions' => [
        'use_network' => [ 'allowed' => true, 'reason' => 'approved', 'policy_version' => '2026-08-19.1' ],
        'create_group' => [ 'allowed' => false, 'reason' => 'denied', 'policy_version' => '2026-08-19.1' ],
        'manage_learning' => [ 'allowed' => true, 'reason' => 'capability', 'policy_version' => '2026-08-19.1' ],
        'manage_site' => [ 'allowed' => true, 'reason' => 'capability', 'policy_version' => '2026-08-19.1' ],
    ],
];

$actor = $service->get_current_actor();
current_actor_assert( is_array( $actor ), 'authenticated actor did not return an array' );
current_actor_assert( $actor['id'] === 7 && $actor['login'] === 'luke' && $actor['slug'] === 'example-person', 'actor identity is incomplete' );
current_actor_assert( $actor['name'] === 'Example Person' && $actor['roles'] === [ 'administrator', 'iarf_member' ], 'actor display identity or roles changed' );
current_actor_assert( $actor['capabilities'] === [ 'bp_moderate', 'lms_instructor', 'manage_options' ], 'curated capabilities are incomplete or unstable' );
current_actor_assert( $actor['account_state'] === 'approved' && $actor['policy_version'] === '2026-08-19.1', 'policy state was not projected' );
current_actor_assert( $actor['permissions']['create_group']['allowed'] === false, 'denied policy decisions were discarded' );
current_actor_assert( $actor['mcp_scope']['gateway_access'] === true, 'administrator MCP gateway access was not reported' );
current_actor_assert( $actor['mcp_scope']['route_authorization'] === 'per-route', 'MCP route authorization boundary is unclear' );
current_actor_assert( $actor['mcp_scope']['allowed_actions'] === [ 'manage_learning', 'manage_site', 'use_network' ], 'allowed MCP action summary is incorrect' );

$GLOBALS['current_actor_caps'] = [];
$GLOBALS['current_actor_super_admin'] = true;
$super_admin_actor = $service->get_current_actor();
current_actor_assert( $super_admin_actor['mcp_scope']['gateway_access'] === true, 'super-admin MCP gateway access was not reported' );
current_actor_assert( in_array( 'super_admin', $super_admin_actor['capabilities'], true ), 'super-admin capability was omitted' );

$GLOBALS['current_actor_user'] = (object) [ 'ID' => 0 ];
$anonymous = $service->get_current_actor();
current_actor_assert( $anonymous instanceof WP_Error, 'anonymous current-actor read did not fail closed' );
current_actor_assert( $anonymous->get_error_code() === 'iarf_not_authenticated', 'anonymous current-actor error code changed' );
current_actor_assert( ( $anonymous->get_error_data()['status'] ?? 0 ) === 401, 'anonymous current-actor status changed' );

echo "Current actor endpoint test passed.\n";
