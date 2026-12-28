<?php
/**
 * The discussion topic and poll-in-a-post forms against their shared fixtures. The
 * bodies go through the request arguments the activity controller registers, as
 * WordPress applies them to a JSON body, and then through the write contract that the
 * create handler runs first. Needs WordPress core (see
 * tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once $plugin_inc . '/class-activity-write-contract.php';

$controller = $plugin_inc . '/api/class-activity-controller.php';
$class      = IARF_Activity_Controller::class;
$contract   = static fn( array $params ) => IARF_Activity_Write_Contract::normalize( $params );

form_payloads_run( 'discussion-topic', $controller, $class, $contract );
form_payloads_run( 'discussion-poll', $controller, $class, $contract );
