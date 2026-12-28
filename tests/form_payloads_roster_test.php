<?php
/**
 * The roster container create and save bodies against their shared fixtures. The bodies go through the
 * arguments the roster controller registers, in WordPress's own WP_REST_Request. The service writes the
 * container, so the bodies stop at the argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$controller = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php';
$identity   = static fn( array $params ): array => $params;

form_payloads_run( 'roster-containers-create', $controller, IARF_Cal_REST_Roster_Controller::class, $identity );
form_payloads_run( 'roster-containers-update', $controller, IARF_Cal_REST_Roster_Controller::class, $identity );
