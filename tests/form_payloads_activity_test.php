<?php
/**
 * The activity post, reply and edit forms against their shared fixtures. Each body
 * goes through the request arguments the controller registers, as WordPress applies
 * them to a JSON body. The create and reply bodies then go through the write contract
 * that the create handler runs first. The edit handler reads its JSON itself, so its
 * bodies stop at the argument gate, with the fields it reads reported as sent. Needs
 * WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once $plugin_inc . '/class-activity-write-contract.php';

$controller = $plugin_inc . '/api/class-activity-controller.php';
$class      = IARF_Activity_Controller::class;
$contract   = static fn( array $params ) => IARF_Activity_Write_Contract::normalize( $params );
$gate_only  = static fn( array $params ) => $params;

form_payloads_run( 'activity-post', $controller, $class, $contract );
form_payloads_run( 'activity-reply', $controller, $class, $contract );
form_payloads_run( 'activity-post-edit', $controller, $class, $gate_only );

// The route refuses "theme": null, so the app leaves the key out when it has no theme.
$args    = form_payloads_route_args( $controller, $class, '/iarf/v1/activity', 'POST' );
$refused = form_payloads_gate(
	array( 'content' => '<p>Czy to działa?</p>', 'component' => 'activity', 'type' => 'activity_update', 'theme' => null ),
	$args,
	$contract
);
if ( 400 !== $refused['status'] ) {
	fwrite( STDERR, "FAIL activity: a null theme was accepted (status {$refused['status']})\n" );
	exit( 1 );
}
fwrite( STDOUT, "ok activity: a null theme is refused\n" );
