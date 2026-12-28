<?php
/**
 * One LMS write gate for the localisation migration, asked by every controller that writes.
 *
 * Each controller's gate runs as its real method on an instance built without its constructor,
 * over stubbed options. The shared rule and the refusal's words must agree for every caller.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/' );

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $key, $default = false ) { return $GLOBALS['gate_options'][ $key ] ?? $default; }

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $plugin . '/services/class-lms-migration-gate.php';
require_once $plugin . '/api/class-course-resource-controller.php';
require_once $plugin . '/api/class-course-resource-library-controller.php';
require_once $plugin . '/api/class-course-resource-workflow-controller.php';
require_once $plugin . '/api/class-lms-api-controller.php';

$checks = 0;
$check  = static function ( bool $ok, string $why ) use ( &$checks ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "LMS migration gate test failed: {$why}\n" );
		exit( 1 );
	}
	++$checks;
};

$states = array(
	'pending flag set'   => array( 'iarf_lms_localization_migration_pending' => '1', 'iarf_lms_db_version' => '1.14.4' ),
	'pending flag unset' => array( 'iarf_lms_db_version' => '1.14.4' ),
	'schema below 1.11.1' => array( 'iarf_lms_localization_migration_pending' => '0', 'iarf_lms_db_version' => '1.11.0' ),
	'ready at 1.11.1'    => array( 'iarf_lms_localization_migration_pending' => '0', 'iarf_lms_db_version' => '1.11.1' ),
	'ready at 1.14.4'    => array( 'iarf_lms_localization_migration_pending' => '0', 'iarf_lms_db_version' => '1.14.4' ),
);
$ready_states = array( 'ready at 1.11.1', 'ready at 1.14.4' );

// The three error-returning gates and the boolean gate of the API controller, which answers false.
$gates = array(
	array( IARF_LMS_Course_Resource_Controller::class, 'authoring_enabled', true ),
	array( IARF_LMS_Course_Resource_Library_Controller::class, 'require_authoring_ready', true ),
	array( IARF_LMS_Course_Resource_Workflow_Controller::class, 'migration_ready', true ),
	array( IARF_LMS_API_Controller::class, 'migration_ready', false ),
);

foreach ( $states as $name => $options ) {
	$GLOBALS['gate_options'] = $options;
	$ready                   = in_array( $name, $ready_states, true );
	$check( IARF_LMS_Migration_Gate::writes_enabled() === $ready, "the shared gate answers wrongly for {$name}" );

	foreach ( $gates as $gate ) {
		[ $class, $method, $returns_error ] = $gate;
		$controller                         = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
		$result                             = ( new ReflectionMethod( $class, $method ) )->invoke( $controller );
		if ( ! $returns_error ) {
			$check( $ready ? true === $result : false === $result, "{$class}::{$method} answers wrongly ({$name})" );
			continue;
		}
		if ( $ready ) {
			$check( true === $result, "{$class}::{$method} refused a site that is ready ({$name})" );
			continue;
		}
		$check( $result instanceof WP_Error, "{$class}::{$method} let writes through ({$name})" );
		$check( 'lms_migration_pending' === $result->get_error_code(), "{$class}::{$method} changed the error code ({$name})" );
		$check( 503 === ( $result->get_error_data()['status'] ?? null ), "{$class}::{$method} changed the status ({$name})" );
		$check( IARF_LMS_Migration_Gate::MESSAGE === $result->get_error_message(), "{$class}::{$method} words its refusal differently ({$name})" );
	}

	if ( ! $ready ) {
		$pending = ( new ReflectionMethod( IARF_LMS_API_Controller::class, 'migration_pending_error' ) )->invoke(
			( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor()
		);
		$check( $pending instanceof WP_Error && IARF_LMS_Migration_Gate::MESSAGE === $pending->get_error_message(), "migration_pending_error words its refusal differently ({$name})" );
	}
}

$check( ! str_contains( IARF_LMS_Migration_Gate::MESSAGE, 'migration apply' ), 'the refusal still sends administrators to a command that refuses on current schemas' );

echo 'LMS migration gate test passed (' . $checks . " checks).\n";
