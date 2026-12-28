<?php
/**
 * Work collected during a request runs once after the response has gone out, in the order it was
 * collected. One piece of work that throws does not stop the next, and the failure is logged without
 * the text of the error. Where the server cannot finish the response, nothing runs and the caller is
 * told so.
 */
declare(strict_types=1);
function iarf_network_short_name(): string { return 'IARF'; }

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['hooks'] = [];
$GLOBALS['order'] = [];
$GLOBALS['finished_response'] = 0;

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['hooks'][ $hook ][] = [ $callback, $priority ];
}


if ( ! function_exists( 'fastcgi_finish_request' ) ) {
	function fastcgi_finish_request(): bool {
		$GLOBALS['finished_response']++;
		$GLOBALS['order'][] = 'response finished';
		return true;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/after-response.php';

$assertions = 0;
function after_response_assert( bool $condition, string $message ): void {
	global $assertions;
	$assertions++;
	if ( ! $condition ) {
		fwrite( STDERR, "After-response work test failed: {$message}\n" );
		exit( 1 );
	}
}

// 1. Collecting work runs nothing, and the shutdown flush is registered once however much work is collected.
$GLOBALS['order'] = [];
after_response_assert( iarf_run_after_response( static function () { $GLOBALS['order'][] = 'first'; } ) === true, 'work is accepted when the response can be finished' );
after_response_assert( iarf_run_after_response( static function () { $GLOBALS['order'][] = 'second'; } ) === true, 'a second piece of work is accepted' );
after_response_assert( [] === $GLOBALS['order'], 'collected work does not run during the request' );
after_response_assert( 1 === count( $GLOBALS['hooks']['shutdown'] ?? [] ), 'one shutdown action is registered for all the work, got ' . count( $GLOBALS['hooks']['shutdown'] ?? [] ) );
after_response_assert( ( $GLOBALS['hooks']['shutdown'][0][1] ?? 0 ) >= 100, 'the shutdown action is late, after the other shutdown actions' );

// 2. The flush finishes the response first, then runs the work once, in order, with the user's disconnect ignored.
iarf_after_response_flush();
after_response_assert( [ 'response finished', 'first', 'second' ] === $GLOBALS['order'], 'the response is finished before the work runs, in collection order, got ' . json_encode( $GLOBALS['order'] ) );
after_response_assert( 1 === ignore_user_abort(), 'the work carries on when the user has gone away' );
iarf_after_response_flush();
after_response_assert( 1 === $GLOBALS['finished_response'], 'a second flush does not repeat the work or the response' );

// 3. A piece of work that throws is logged without its message, and the next piece still runs.
$log = tempnam( sys_get_temp_dir(), 'after-response-log-' );
ini_set( 'error_log', $log );
ini_set( 'log_errors', '1' );
$GLOBALS['order'] = [];
iarf_run_after_response( static function () { throw new RuntimeException( 'Could not reach member@example.test with secret text' ); } );
iarf_run_after_response( static function () { $GLOBALS['order'][] = 'after the failure'; } );
iarf_after_response_flush();
after_response_assert( [ 'response finished', 'after the failure' ] === $GLOBALS['order'], 'the work after a failure still runs, got ' . json_encode( $GLOBALS['order'] ) );
$logged = (string) file_get_contents( $log );
after_response_assert( str_contains( $logged, 'RuntimeException' ), 'the failure is logged with its class' );
after_response_assert( ! str_contains( $logged, 'member@example.test' ) && ! str_contains( $logged, 'secret text' ), 'the log keeps the error text, and so any personal data in it, out' );
unlink( $log );

// 4. Where the response cannot be finished (no fastcgi_finish_request, another server), nothing is collected and the caller is told.
IARF_After_Response::$available = false;
$GLOBALS['order'] = [];
after_response_assert( iarf_run_after_response( static function () { $GLOBALS['order'][] = 'never'; } ) === false, 'work is refused when the response cannot be finished' );
iarf_after_response_flush();
after_response_assert( [] === $GLOBALS['order'], 'refused work never runs' );
IARF_After_Response::$available = null;

// 5. Work sees the budget that the whole run shares, and the budget counts down from twenty seconds.
$GLOBALS['order'] = [];
iarf_run_after_response( static function () { $GLOBALS['order'][] = (int) round( iarf_after_response_budget_left() ); } );
iarf_after_response_flush();
after_response_assert( [ 'response finished', 20 ] === $GLOBALS['order'], 'the shared budget is twenty seconds at the start, got ' . json_encode( $GLOBALS['order'] ) );
iarf_after_response_set_deadline( 0.0 );
after_response_assert( 0.0 >= iarf_after_response_budget_left(), 'a budget that has been used up reports nothing left' );

echo "After-response work test passed ({$assertions} assertions).\n";
