<?php
/**
 * The group contact create and edit bodies against their shared fixtures. The bodies go through the
 * arguments the contacts controller registers, in WordPress's own WP_REST_Request. The service writes
 * contacts, so the bodies stop at the argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$controller = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-group-contacts-controller.php';
$identity   = static fn( array $params ): array => $params;

form_payloads_run( 'contacts-create', $controller, IARF_Group_Contacts_Controller::class, $identity );
form_payloads_run( 'contacts-update', $controller, IARF_Group_Contacts_Controller::class, $identity );
