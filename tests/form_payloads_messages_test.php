<?php
/**
 * The private message forms against their shared fixtures: a new conversation or reply
 * (the send), the edit of a message's text and attachment, and the rename of a
 * conversation. Each body goes through the request arguments the messaging controller
 * registers, in WordPress's own WP_REST_Request. The send body then goes through the
 * service's own validation, which the send handler runs before anything is written. The
 * edit and rename handlers read their JSON and write to the database, so their bodies stop
 * at the argument gate. Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$plugin     = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
$controller = $plugin . '/api/class-messaging-controller.php';
require_once $plugin . '/services/class-messaging-service.php';

$service  = ( new ReflectionClass( IARF_Messaging_Service::class ) )->newInstanceWithoutConstructor();
$validate = new ReflectionMethod( $service, 'validate_send_message_input' );
$validate->setAccessible( true );

form_payloads_run(
	'messages-send',
	$controller,
	IARF_Messaging_Controller::class,
	static fn( array $params ): mixed => $validate->invoke( $service, $params )
);
form_payloads_run(
	'messages-update',
	$controller,
	IARF_Messaging_Controller::class,
	static fn( array $params ): array => $params
);
form_payloads_run(
	'messages-thread-subject',
	$controller,
	IARF_Messaging_Controller::class,
	static fn( array $params ): array => $params
);
