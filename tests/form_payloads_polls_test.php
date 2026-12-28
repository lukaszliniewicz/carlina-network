<?php
/**
 * The scheduling poll create body against its shared fixture. The body goes through the arguments the
 * polls controller registers, in WordPress's own WP_REST_Request. The service writes the poll, so the
 * body stops at the argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$controller = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-polls-controller.php';
$identity   = static fn( array $params ): array => $params;

form_payloads_run( 'polls-create', $controller, IARF_Polls_Controller::class, $identity );
