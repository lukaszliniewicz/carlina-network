<?php
/**
 * The member profile and notification preference writes against their shared fixtures. The bodies go
 * through the arguments the member controller registers, in WordPress's own WP_REST_Request. The
 * service stores the values, so the bodies stop at the argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$controller = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';
$identity   = static fn( array $params ): array => $params;

form_payloads_run( 'notifications', $controller, IARF_Member_Controller::class, $identity );
form_payloads_run( 'member-profile', $controller, IARF_Member_Controller::class, $identity );
