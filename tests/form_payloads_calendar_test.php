<?php
/**
 * The calendar event create and update bodies against their shared fixtures. The bodies go through
 * the arguments the events controller registers, in WordPress's own WP_REST_Request. The handler
 * writes events, so the bodies stop at the argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$controller = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php';
$identity   = static fn( array $params ): array => $params;

form_payloads_run( 'calendar-events-create', $controller, IARF_Cal_REST_Events_Controller::class, $identity );
form_payloads_run( 'calendar-events-update', $controller, IARF_Cal_REST_Events_Controller::class, $identity );
