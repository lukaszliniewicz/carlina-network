<?php
/**
 * The course save, the course create and the lesson text save against their shared fixtures. The routes
 * are registered from a rest_api_init closure in routes.php, so the arguments come from running that hook
 * against a capture server. The stub below stands in for the controller's constructor only: the
 * closure needs an object for its callbacks, which are never called here. The services stop at the
 * argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $default;
	}
}
if ( ! function_exists( 'iarf_get_config_secret' ) ) {
	function iarf_get_config_secret( $name ) {
		return '';
	}
}

$routes   = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php';
$identity = static fn( array $params ): array => $params;

form_payloads_run( 'courses-create', $routes, null, $identity );
form_payloads_run( 'courses-update', $routes, null, $identity );
form_payloads_run( 'lesson-page-update', $routes, null, $identity );
