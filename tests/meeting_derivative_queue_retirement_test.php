<?php
/**
 * The retired meeting derivative queue: its processor, cron event and WP-CLI command are gone, the other meeting
 * media commands stay, and the upgrade step deletes the queue option only when no entry is left in it.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );

$GLOBALS['retirement_options'] = [];
$GLOBALS['retirement_hooks']   = [];

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['retirement_options'] ) ? $GLOBALS['retirement_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['retirement_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['retirement_options'][ $name ] );
	return true;
}
function add_action( $hook, $callback, ...$rest ) {
	unset( $callback, $rest );
	$GLOBALS['retirement_hooks'][] = $hook;
	return true;
}

final class WP_CLI {
	public static array $commands = [];
	public static function add_command( $name, $callable ) {
		unset( $callable );
		self::$commands[] = $name;
	}
	public static function line( $text ) {
		unset( $text );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-artifact-media-service.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Meeting derivative queue retirement test failed: {$message}\n" );
		exit( 1 );
	}
};

$queue = 'iarf_network_meeting_artifact_derivative_queue';
$retire = [ IARF_Meeting_Artifact_Media_Service::class, 'retire_derivative_queue' ];

$GLOBALS['retirement_options'][ $queue ] = [];
$assert( true === call_user_func( $retire ), 'the upgrade step reports success' );
$assert( ! array_key_exists( $queue, $GLOBALS['retirement_options'] ), 'an empty queue option is deleted on upgrade' );

$entries = [ '41' => [ 'reason' => 'updated', 'attempts' => 0 ] ];
$GLOBALS['retirement_options'][ $queue ] = $entries;
call_user_func( $retire );
$assert( ( $GLOBALS['retirement_options'][ $queue ] ?? null ) === $entries, 'a queue that still holds entries is kept unchanged' );

unset( $GLOBALS['retirement_options'][ $queue ] );
call_user_func( $retire );
$assert( ! array_key_exists( $queue, $GLOBALS['retirement_options'] ), 'the upgrade step writes nothing when the option is absent' );

$assert( ! method_exists( IARF_Meeting_Artifact_Media_Service::class, 'process_artifact_derivative_queue' ), 'the queue processor is removed' );
$assert( ! method_exists( IARF_Meeting_Artifact_Media_Service::class, 'schedule_artifact_processing_event' ), 'the queue scheduler is removed' );

IARF_Meeting_Artifact_Media_Service::register_artifact_media_hooks();
$assert( ! in_array( 'iarf_network_process_meeting_artifact_derivatives', $GLOBALS['retirement_hooks'], true ), 'no cron event is hooked to the queue' );
$assert( ! in_array( 'iarf-network-media process-meeting-derivatives', WP_CLI::$commands, true ), 'the queue command is not registered' );
foreach ( [ 'iarf-network-media local-meeting-originals', 'iarf-network-media audit-meeting-artifacts', 'iarf-network-media migrate-meeting-artifacts' ] as $command ) {
	$assert( in_array( $command, WP_CLI::$commands, true ), "{$command} is still registered" );
}

echo "Meeting derivative queue retirement test passed.\n";
